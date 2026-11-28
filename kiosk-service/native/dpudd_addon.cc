#include <napi.h>

// DigitalPersona SDK
#include <dpfpdd.h>
#include <dpfj.h>

#include <algorithm>
#include <iomanip>
#include <mutex>
#include <sstream>
#include <string>
#include <vector>

// DigitalPersona FMD constants (if not in SDK headers)
#ifndef MAX_FMD_SIZE
#define MAX_FMD_SIZE 8192
#endif

#ifndef DPFJ_SUCCESS
#define DPFJ_SUCCESS 0
#endif

#ifndef DPFJ_POSITION_UNKNOWN
#define DPFJ_POSITION_UNKNOWN 0
#endif

#ifndef DPFJ_FMD_ANSI_378_2004
#define DPFJ_FMD_ANSI_378_2004 0x001B0202
#endif

#ifndef DPFJ_PROBABILITY_ONE
#define DPFJ_PROBABILITY_ONE 0x7fffffff
#endif

namespace {
std::mutex g_mutex;
bool g_initialized = false;
DPFPDD_DEV g_dev = nullptr;
std::string g_dev_name;
std::string g_dev_product;
bool g_dev_is_wbf = false;

std::string FormatRc(const int rc) {
  std::ostringstream oss;
  oss << rc << " (0x" << std::hex << std::uppercase << std::setw(8) << std::setfill('0') << rc << ")";
  return oss.str();
}

int EnsureInitializedLocked(std::string* err) {
  if (g_initialized) {
    return DPFPDD_SUCCESS;
  }

  const int rc = dpfpdd_init();
  if (rc != DPFPDD_SUCCESS) {
    if (err) *err = "dpfpdd_init failed: " + FormatRc(rc);
    return rc;
  }

  g_initialized = true;
  return DPFPDD_SUCCESS;
}

struct DeviceInfo {
  std::string name;
  std::string vendor;
  std::string product;
  std::string serial;
};

std::vector<DeviceInfo> QueryDevicesLocked(std::string* err) {
  unsigned int dev_cnt = 0;
  int rc = dpfpdd_query_devices(&dev_cnt, nullptr);
  if (rc != DPFPDD_SUCCESS && rc != DPFPDD_E_MORE_DATA) {
    if (err) *err = "dpfpdd_query_devices(dev_cnt) failed: " + FormatRc(rc);
    return {};
  }

  if (dev_cnt == 0) {
    return {};
  }

  std::vector<DPFPDD_DEV_INFO> infos(dev_cnt);
  for (auto& info : infos) {
    info.size = sizeof(DPFPDD_DEV_INFO);
  }

  rc = dpfpdd_query_devices(&dev_cnt, infos.data());
  if (rc != DPFPDD_SUCCESS) {
    if (err) *err = "dpfpdd_query_devices(infos) failed: " + FormatRc(rc);
    return {};
  }

  std::vector<DeviceInfo> out;
  out.reserve(dev_cnt);

  for (unsigned int i = 0; i < dev_cnt; i++) {
    DeviceInfo di;
    di.name = infos[i].name;
    di.vendor = infos[i].descr.vendor_name;
    di.product = infos[i].descr.product_name;
    di.serial = infos[i].descr.serial_num;
    out.push_back(std::move(di));
  }

  return out;
}

Napi::Array DevicesToJs(Napi::Env env, const std::vector<DeviceInfo>& devices) {
  Napi::Array arr = Napi::Array::New(env, devices.size());
  for (size_t i = 0; i < devices.size(); i++) {
    Napi::Object o = Napi::Object::New(env);
    o.Set("name", devices[i].name);
    o.Set("vendor", devices[i].vendor);
    o.Set("product", devices[i].product);
    o.Set("serial", devices[i].serial);
    arr.Set(static_cast<uint32_t>(i), o);
  }
  return arr;
}

// capture -> image -> FMD buffer
class CaptureFmdWorker final : public Napi::AsyncWorker {
 public:
  CaptureFmdWorker(Napi::Env env, Napi::Promise::Deferred deferred, unsigned int timeout_ms)
      : Napi::AsyncWorker(env), deferred_(deferred), timeout_ms_(timeout_ms) {}

  void Execute() override {
    std::lock_guard<std::mutex> lock(g_mutex);

    std::string err;
    int rc = EnsureInitializedLocked(&err);
    if (rc != DPFPDD_SUCCESS) {
      SetError(err);
      return;
    }

    if (!g_dev) {
      // Discover and open the first device.
      auto devices = QueryDevicesLocked(&err);
      if (devices.empty()) {
        SetError("No fingerprint readers detected");
        return;
      }

      g_dev_name = devices[0].name;
      g_dev_product = devices[0].product;
      g_dev_is_wbf = g_dev_product.find("WBF") != std::string::npos;

      if (g_dev_is_wbf) {
        SetError(
            "Fingerprint reader is using a WBF (Windows Biometric Framework) driver (product='" +
            g_dev_product +
            "'). DPFPDD capture commonly fails in this mode. Install the legacy non-WBF DigitalPersona driver and reboot.");
        return;
      }

      rc = dpfpdd_open_ext(const_cast<char*>(g_dev_name.c_str()), DPFPDD_PRIORITY_EXCLUSIVE, &g_dev);
      if (rc != DPFPDD_SUCCESS || !g_dev) {
        SetError("dpfpdd_open_ext failed: " + FormatRc(rc));
        g_dev = nullptr;
        return;
      }
    }

    // Choose a reasonable capture resolution.
    unsigned int resolution = 500;

    // Attempt to query device capabilities for supported resolutions.
    DPFPDD_DEV_CAPS caps_hdr{};
    caps_hdr.size = sizeof(DPFPDD_DEV_CAPS);
    rc = dpfpdd_get_device_capabilities(g_dev, &caps_hdr);
    if (rc == DPFPDD_E_MORE_DATA && caps_hdr.size > sizeof(DPFPDD_DEV_CAPS)) {
      std::vector<unsigned char> caps_buf(caps_hdr.size);
      auto* caps = reinterpret_cast<DPFPDD_DEV_CAPS*>(caps_buf.data());
      caps->size = caps_hdr.size;
      rc = dpfpdd_get_device_capabilities(g_dev, caps);
      if (rc == DPFPDD_SUCCESS && caps->resolution_cnt > 0) {
        resolution = caps->resolutions[0];
      }
    }

    DPFPDD_CAPTURE_PARAM capture_param{};
    capture_param.size = sizeof(DPFPDD_CAPTURE_PARAM);
    capture_param.image_fmt = DPFPDD_IMG_FMT_PIXEL_BUFFER;
    capture_param.image_proc = DPFPDD_IMG_PROC_DEFAULT;
    capture_param.image_res = resolution;

    DPFPDD_CAPTURE_RESULT capture_result{};
    capture_result.size = sizeof(DPFPDD_CAPTURE_RESULT);

    // Some DPFPDD drivers reject the "null buffer" size-probe pattern. Instead, try a
    // bounded buffer first and only retry if the SDK tells us it's too small.
    unsigned int image_buf_cap = 256 * 1024;
    std::vector<unsigned char> image_buf(image_buf_cap);

    unsigned int image_size_inout = static_cast<unsigned int>(image_buf.size());
    rc = dpfpdd_capture(g_dev, &capture_param, timeout_ms_, &capture_result, &image_size_inout, image_buf.data());
    if (rc == DPFPDD_E_MORE_DATA && image_size_inout > image_buf.size()) {
      image_buf.resize(image_size_inout);
      capture_result.size = sizeof(DPFPDD_CAPTURE_RESULT);
      const unsigned int retry_cap = static_cast<unsigned int>(image_buf.size());
      image_size_inout = retry_cap;
      rc = dpfpdd_capture(g_dev, &capture_param, timeout_ms_, &capture_result, &image_size_inout, image_buf.data());
    }

    if (rc != DPFPDD_SUCCESS) {
      SetError("dpfpdd_capture failed: " + FormatRc(rc));
      // Force a reopen on next call; helps after unplug/driver resets.
      dpfpdd_close(g_dev);
      g_dev = nullptr;
      return;
    }

    if (image_size_inout == 0) {
      SetError("dpfpdd_capture returned empty image_size");
      return;
    }

    image_buf.resize(image_size_inout);

    if (!capture_result.success) {
      SetError("Capture failed (success=0), quality=" + std::to_string(capture_result.quality));
      return;
    }

    // Create an ANSI 378 FMD from the raw image.
    std::vector<unsigned char> fmd_buf(MAX_FMD_SIZE);
    unsigned int fmd_size = static_cast<unsigned int>(fmd_buf.size());

    const unsigned int dpi = capture_result.info.res;
    const unsigned int width = capture_result.info.width;
    const unsigned int height = capture_result.info.height;

    const int dpfj_rc = dpfj_create_fmd_from_raw(
        image_buf.data(),
        image_size_inout,
        width,
        height,
        dpi,
        DPFJ_POSITION_UNKNOWN,
        0,
        DPFJ_FMD_ANSI_378_2004,
        fmd_buf.data(),
        &fmd_size);

    if (dpfj_rc != DPFJ_SUCCESS) {
      SetError("dpfj_create_fmd_from_raw failed: " + std::to_string(dpfj_rc));
      return;
    }

    fmd_buf.resize(fmd_size);

    // Save outputs.
    quality_ = capture_result.quality;
    score_ = capture_result.score;
    fmd_ = std::move(fmd_buf);
  }

  void OnOK() override {
    Napi::Env env = Env();
    Napi::Object out = Napi::Object::New(env);
    out.Set("quality", Napi::Number::New(env, static_cast<double>(quality_)));
    out.Set("score", Napi::Number::New(env, static_cast<double>(score_)));
    out.Set("fmd", Napi::Buffer<unsigned char>::Copy(env, fmd_.data(), fmd_.size()));
    deferred_.Resolve(out);
  }

  void OnError(const Napi::Error& e) override {
    deferred_.Reject(e.Value());
  }

 private:
  Napi::Promise::Deferred deferred_;
  unsigned int timeout_ms_;
  unsigned int quality_ = 0;
  unsigned int score_ = 0;
  std::vector<unsigned char> fmd_;
};

/**
 * Synchronous FMD verification using dpfj_compare.
 * 
 * Input: { enrolledFmd: Buffer, probeFmd: Buffer }
 * Returns: { dissimilarity: number, falsematch_rate: number, match_score: number }
 * 
 * The dissimilarity score from dpfj_compare is inversely related to confidence:
 * - 0 = perfect match (identical features)
 * - Higher values = less similar
 * 
 * For DigitalPersona SDK, genuine matches typically have dissimilarity < 20000,
 * while impostor attempts are much higher (> 50000).
 * 
 * We convert dissimilarity to a normalized match_score (0..1) for easier interpretation:
 * - dissimilarity 0 -> match_score 1.0 (perfect)
 * - dissimilarity ~15000 -> match_score ~0.90
 * - dissimilarity ~25000 -> match_score ~0.80
 */
Napi::Value VerifyFmd(const Napi::CallbackInfo& info) {
  Napi::Env env = info.Env();

  if (info.Length() < 2 || !info[0].IsBuffer() || !info[1].IsBuffer()) {
    Napi::TypeError::New(env, "Expected two Buffer arguments: enrolledFmd, probeFmd")
        .ThrowAsJavaScriptException();
    return env.Null();
  }

  Napi::Buffer<unsigned char> enrolledBuf = info[0].As<Napi::Buffer<unsigned char>>();
  Napi::Buffer<unsigned char> probeBuf = info[1].As<Napi::Buffer<unsigned char>>();

  if (enrolledBuf.Length() == 0 || probeBuf.Length() == 0) {
    Napi::Error::New(env, "FMD buffers cannot be empty").ThrowAsJavaScriptException();
    return env.Null();
  }

  // Call dpfj_compare to get dissimilarity score
  // SDK API signature (9 parameters):
  // int dpfj_compare(fmd1_type, fmd1, fmd1_size, fmd1_view_idx,
  //                  fmd2_type, fmd2, fmd2_size, fmd2_view_idx, score*)
  unsigned int dissimilarity = 0;

  const int rc = dpfj_compare(
      DPFJ_FMD_ANSI_378_2004,
      enrolledBuf.Data(),
      static_cast<unsigned int>(enrolledBuf.Length()),
      0,  // view index 0 = first/only view
      DPFJ_FMD_ANSI_378_2004,
      probeBuf.Data(),
      static_cast<unsigned int>(probeBuf.Length()),
      0,  // view index 0 = first/only view
      &dissimilarity);

  if (rc != DPFJ_SUCCESS) {
    std::ostringstream oss;
    oss << "dpfj_compare failed: " << rc << " (0x" << std::hex << std::uppercase
        << std::setw(8) << std::setfill('0') << rc << ")";
    Napi::Error::New(env, oss.str()).ThrowAsJavaScriptException();
    return env.Null();
  }
  
  // This SDK version doesn't provide falsematch_rate as output
  unsigned int falsematch_rate = 0;

  // Convert dissimilarity to a normalized match_score (0..1).
  //
  // IMPORTANT:
  // We want a score that is:
  // - high for genuine matches,
  // - low for impostors,
  // - and (crucially) preserves separation between candidates so the /identify
  //   endpoint's "margin" check can work.
  //
  // A too-flat mapping near 1.0 can cause many candidates to cluster around ~1.0
  // (even if their dissimilarity values are meaningfully different), which then
  // makes (bestScore - secondBestScore) < margin and identification fails.
  double match_score;
  if (dissimilarity == 0) {
    match_score = 1.0;
  } else if (dissimilarity == DPFJ_PROBABILITY_ONE || dissimilarity >= 1000000000) {
    // Definite non-match (INT_MAX or very large values) - score near zero
    match_score = 0.0;
  } else {
    // Inverse curve: match_score = 1 / (1 + (dissimilarity / scale_factor)^exponent)
    // Keep this aligned with server.js so debug output reports the same 0..1 score.
    const double scale_factor = 100000.0;
    const double exponent = 1.2;
    const double ratio = static_cast<double>(dissimilarity) / scale_factor;
    match_score = 1.0 / (1.0 + std::pow(ratio, exponent));
  }

  Napi::Object result = Napi::Object::New(env);
  result.Set("dissimilarity", Napi::Number::New(env, static_cast<double>(dissimilarity)));
  result.Set("falsematch_rate", Napi::Number::New(env, static_cast<double>(falsematch_rate)));
  result.Set("match_score", Napi::Number::New(env, match_score));

  return result;
}

Napi::Value Initialize(const Napi::CallbackInfo& info) {
  Napi::Env env = info.Env();

  std::lock_guard<std::mutex> lock(g_mutex);
  std::string err;
  int rc = EnsureInitializedLocked(&err);
  if (rc != DPFPDD_SUCCESS) {
    Napi::Error::New(env, err).ThrowAsJavaScriptException();
    return env.Null();
  }

  auto devices = QueryDevicesLocked(&err);

  Napi::Object out = Napi::Object::New(env);
  out.Set("devices", DevicesToJs(env, devices));

  return out;
}

Napi::Value CaptureFmd(const Napi::CallbackInfo& info) {
  Napi::Env env = info.Env();

  unsigned int timeout_ms = 10000;
  if (info.Length() >= 1 && info[0].IsNumber()) {
    const double t = info[0].As<Napi::Number>().DoubleValue();
    if (t > 0) {
      const double capped = std::min(t, 60000.0);
      timeout_ms = static_cast<unsigned int>(capped);
    }
  }

  auto deferred = Napi::Promise::Deferred::New(env);
  (new CaptureFmdWorker(env, deferred, timeout_ms))->Queue();
  return deferred.Promise();
}

Napi::Value Shutdown(const Napi::CallbackInfo& info) {
  Napi::Env env = info.Env();

  std::lock_guard<std::mutex> lock(g_mutex);

  if (g_dev) {
    dpfpdd_close(g_dev);
    g_dev = nullptr;
  }

  if (g_initialized) {
    dpfpdd_exit();
    g_initialized = false;
  }

  return env.Undefined();
}

Napi::Object Init(Napi::Env env, Napi::Object exports) {
  exports.Set("initialize", Napi::Function::New(env, Initialize));
  exports.Set("captureFmd", Napi::Function::New(env, CaptureFmd));
  exports.Set("verifyFmd", Napi::Function::New(env, VerifyFmd));
  exports.Set("shutdown", Napi::Function::New(env, Shutdown));
  return exports;
}
}  // namespace

NODE_API_MODULE(dpudd_addon, Init)
