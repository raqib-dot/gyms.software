#include "GenerateDialog.h"

#include "BundleBuilder.h"
#include "CryptoUtils.h"
#include "ProductNames.h"
#include "SchemaValidator.h"

#include "imgui.h"

#include <Windows.h>
#include <shellapi.h>

#include <cctype>
#include <chrono>
#include <cmath>
#include <ctime>
#include <filesystem>
#include <system_error>
#include <utility>
#include <vector>

namespace ks::configurator {

namespace {

std::string SanitizeFolderName(std::string name) {
  for (char& ch : name) {
    if (!(std::isalnum(static_cast<unsigned char>(ch)) || ch == '-' || ch == '_')) {
      ch = '-';
    }
  }
  if (name.empty()) {
    name = ks::installer::product::kServiceNameDefaultUtf8;
  }
  return name;
}

std::string BuildTimestamp() {
  const auto now = std::chrono::system_clock::now();
  const auto tt = std::chrono::system_clock::to_time_t(now);

  std::tm localTm{};
  localtime_s(&localTm, &tt);

  char buffer[64]{};
  std::strftime(buffer, sizeof(buffer), "%Y-%m-%d_%H%M%S", &localTm);
  return std::string(buffer);
}

// service_name from the template; a missing, non-string or empty value falls back to the product default.
std::string ServiceNameFromModel(const nlohmann::json& model) {
  if (model.is_object()) {
    const auto it = model.find("service_name");
    if (it != model.end() && it->is_string()) {
      const std::string value = it->get<std::string>();
      if (!value.empty()) {
        return value;
      }
    }
  }
  return ks::installer::product::kServiceNameDefaultUtf8;
}

} // namespace

GenerateDialog::~GenerateDialog() {
  if (worker_.joinable()) {
    worker_.join();
  }
}

void GenerateDialog::RenderEmbeddedAction(GuiState& state, const ImVec2& buttonSize) {
  if (ImGui::Button("Deploy Packages", buttonSize)) {
    HandleGenerateRequest(state);
  }
}

void GenerateDialog::Render(GuiState& state) {
  if (openPopup_) {
    ImGui::OpenPopup("Deploy Packages");
    openPopup_ = false;
  }

  if (!ImGui::BeginPopupModal("Deploy Packages", nullptr, ImGuiWindowFlags_AlwaysAutoResize)) {
    return;
  }

  const bool running = running_.load();
  const bool completed = completed_.load();
  const bool success = success_.load();

  std::string finalError;
  std::filesystem::path outputFolder;
  {
    std::lock_guard<std::mutex> lock(mutex_);
    finalError = finalError_;
    outputFolder = outputFolder_;
  }

  if (running) {
    ImGui::TextUnformatted("Building the bundle...");
    const float pulse = static_cast<float>(std::fmod(ImGui::GetTime(), 1.0));
    ImGui::ProgressBar(pulse, ImVec2(420.0f, 0.0f), "Working");
  } else if (completed) {
    if (success) {
      ImGui::TextColored(ImVec4(0.20f, 0.85f, 0.40f, 1.0f), "Bundle ready.");
    } else {
      ImGui::TextColored(ImVec4(0.95f, 0.35f, 0.35f, 1.0f), "Bundle failed.");
      if (!finalError.empty()) {
        ImGui::TextWrapped("%s", finalError.c_str());
      }
    }
  }

  ImGui::Separator();
  ImGui::TextUnformatted("Log");
  ImGui::BeginChild("##gen_logs", ImVec2(720.0f, 300.0f), ImGuiChildFlags_Borders);
  for (const auto& line : SnapshotLogs()) {
    ImGui::TextWrapped("%s", line.c_str());
  }
  ImGui::EndChild();

  if (completed && success && !appliedResultToState_) {
    state.lastGeneratedOutput = WideToUtf8(outputFolder.wstring());
    state.SetStatus("Bundle written: " + state.lastGeneratedOutput);
    appliedResultToState_ = true;
  }

  if (completed && success) {
    if (ImGui::Button("Open bundle folder")) {
      ShellExecuteW(nullptr, L"open", outputFolder.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
    }
    ImGui::SameLine();
  }

  if (!running && ImGui::Button("Close")) {
    ImGui::CloseCurrentPopup();
  }

  ImGui::EndPopup();
}

void GenerateDialog::HandleGenerateRequest(GuiState& state) {
  if (running_) {
    return;
  }

  if (!state.signingKeyActive) {
    BlockGeneration(state,
        "Signing key is required. Generate a key pair under Cryptographic Settings.",
        "No signing key pair. Generate one under Cryptographic Settings in the left panel.",
        "Blocked: no signing key pair.");
    return;
  }

  const auto issues = SchemaValidator::Validate(state.model, state.repoRootPath);
  state.validationIssues = issues;
  state.validationDirty = false;

  if (SchemaValidator::HasErrors(issues)) {
    BlockGeneration(state,
        "Fix the validation errors before deploying.",
        "The template has validation errors. The Validation panel lists them.",
        "Blocked: validation errors.");
    return;
  }

  StartGeneration(state);
}

void GenerateDialog::BlockGeneration(GuiState& state, std::string status, std::string error, std::string logLine) {
  state.SetStatus(std::move(status));

  {
    std::lock_guard<std::mutex> lock(mutex_);
    logs_.clear();
    logs_.push_back(std::move(logLine));
    finalError_ = std::move(error);
    outputFolder_.clear();
  }

  appliedResultToState_ = true;
  success_ = false;
  completed_ = true;
  openPopup_ = true;
}

void GenerateDialog::StartGeneration(const GuiState& state) {
  if (worker_.joinable()) {
    worker_.join();
  }

  GenerationRequest request;
  request.model = state.model;
  request.genericInstallerPath = state.genericInstallerPath;
  request.signingPrivateKeyPath = state.signingPrivateKeyPath;
  request.signingPublicKeyPath = state.signingPublicKeyPath;
  request.outputRootPath = state.outputRootPath;
  request.repoRootPath = state.repoRootPath;
  request.encryptionKeyBase64 = state.encryptionKeyBase64;
  request.autoZipOutput = state.autoZipOutput;

  {
    std::lock_guard<std::mutex> lock(mutex_);
    logs_.clear();
    finalError_.clear();
    outputFolder_.clear();
  }

  running_ = true;
  completed_ = false;
  success_ = false;
  appliedResultToState_ = false;
  openPopup_ = true;

  worker_ = std::thread([this, request]() mutable {
    RunGeneration(std::move(request));
  });
}

void GenerateDialog::RunGeneration(GenerationRequest request) {
  using ks::installer::BundleBuilder;
  using ks::installer::BundleRequest;

  auto fail = [&](std::string message) {
    AppendLog("[ERROR] " + message);
    {
      std::lock_guard<std::mutex> lock(mutex_);
      finalError_ = std::move(message);
    }
    success_ = false;
    completed_ = true;
    running_ = false;
  };

  AppendLog("Checking inputs...");

  if (!request.model.is_object()) {
    fail("Template root must be a JSON object.");
    return;
  }

  std::error_code ec;

  if (request.genericInstallerPath.empty()) {
    fail("Installer binary is not set. Point it at KioskServiceInstaller.exe.");
    return;
  }
  if (!std::filesystem::is_regular_file(request.genericInstallerPath, ec)) {
    fail("Installer not found: " + WideToUtf8(request.genericInstallerPath.wstring())
         + ". Build KioskServiceInstaller.exe or point Installer binary at it.");
    return;
  }
  if (!std::filesystem::is_regular_file(request.signingPrivateKeyPath, ec)) {
    fail("Signing private key not found: " + WideToUtf8(request.signingPrivateKeyPath.wstring()));
    return;
  }
  if (!std::filesystem::is_regular_file(request.signingPublicKeyPath, ec)) {
    fail("Signing public key not found: " + WideToUtf8(request.signingPublicKeyPath.wstring()));
    return;
  }
  if (request.repoRootPath.empty()) {
    fail("Repository root is not set. Pick the folder that contains kiosk-service\\package.json.");
    return;
  }
  if (!std::filesystem::is_directory(request.repoRootPath, ec)) {
    fail("Repository root is not a folder: " + WideToUtf8(request.repoRootPath.wstring()));
    return;
  }
  if (!std::filesystem::exists(request.repoRootPath / L"kiosk-service" / L"package.json", ec)) {
    AppendLog("[WARN] " + WideToUtf8(request.repoRootPath.wstring())
              + " has no kiosk-service\\package.json. Relative paths under files may not resolve.");
  }

  std::filesystem::create_directories(request.outputRootPath, ec);
  if (ec) {
    fail("Unable to create the output folder: " + ec.message());
    return;
  }

  const std::string folderName = "Deploy-" + SanitizeFolderName(ServiceNameFromModel(request.model)) + "-" + BuildTimestamp();
  const std::filesystem::path outputFolder = request.outputRootPath / Utf8ToWide(folderName);
  std::filesystem::create_directories(outputFolder, ec);
  if (ec) {
    fail("Unable to create the bundle folder: " + ec.message());
    return;
  }

  {
    std::lock_guard<std::mutex> lock(mutex_);
    outputFolder_ = outputFolder;
  }
  AppendLog("Bundle folder: " + WideToUtf8(outputFolder.wstring()));

  BundleRequest bundle;

  // The private key and the encryption key are zeroed however this function returns.
  struct WipeOnExit {
    BundleRequest& target;
    ~WipeOnExit() {
      ks::installer::crypto::SecureWipe(target.encryptionKey);
      ks::installer::crypto::SecureWipe(target.signingPrivateKey);
    }
  } wipeOnExit{bundle};

  std::string error;
  if (!ks::installer::crypto::ReadBinaryFile(request.signingPrivateKeyPath.wstring(), bundle.signingPrivateKey, error)) {
    fail("Failed reading the signing private key: " + error);
    return;
  }
  if (!ks::installer::crypto::ReadBinaryFile(request.signingPublicKeyPath.wstring(), bundle.signingPublicKey, error)) {
    fail("Failed reading the signing public key: " + error);
    return;
  }

  if (request.encryptionKeyBase64.empty()) {
    if (!ks::installer::crypto::GenerateRandomBytes(32, bundle.encryptionKey, error)) {
      fail("Failed generating the encryption key: " + error);
      return;
    }
    AppendLog("Generated a random encryption key; it is saved as config.key in the bundle.");
  } else if (!ks::installer::crypto::Base64Decode(request.encryptionKeyBase64, bundle.encryptionKey, error)) {
    fail("Encryption key is not valid base64: " + error);
    return;
  }
  if (bundle.encryptionKey.size() != 32) {
    fail("Encryption key must decode to exactly 32 bytes (got " + std::to_string(bundle.encryptionKey.size()) + ").");
    return;
  }

  bundle.manifest = std::move(request.model);
  bundle.repoRoot = request.repoRootPath;
  bundle.installerBinary = request.genericInstallerPath;
  bundle.outputFolder = outputFolder;
  bundle.writeKeyFile = true;
  bundle.autoZip = request.autoZipOutput;

  const BundleBuilder::LogSink sink = [this](const std::string& line) { AppendLog(line); };
  if (!BundleBuilder::Build(bundle, sink, error)) {
    fail(error.empty() ? std::string("Bundle build failed.") : error);
    return;
  }

  AppendLog("Bundle ready: " + WideToUtf8(outputFolder.wstring()));

  success_ = true;
  completed_ = true;
  running_ = false;
}

void GenerateDialog::AppendLog(std::string line) {
  std::lock_guard<std::mutex> lock(mutex_);
  logs_.push_back(std::move(line));
}

std::vector<std::string> GenerateDialog::SnapshotLogs() const {
  std::lock_guard<std::mutex> lock(mutex_);
  return logs_;
}

std::wstring GenerateDialog::Utf8ToWide(const std::string& input) {
  if (input.empty()) {
    return {};
  }

  const int required = MultiByteToWideChar(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), nullptr, 0);
  if (required <= 0) {
    return {};
  }

  std::wstring out(static_cast<std::size_t>(required), L'\0');
  const int written = MultiByteToWideChar(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), out.data(), required);
  if (written != required) {
    return {};
  }

  return out;
}

std::string GenerateDialog::WideToUtf8(const std::wstring& input) {
  if (input.empty()) {
    return {};
  }

  const int required = WideCharToMultiByte(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), nullptr, 0, nullptr, nullptr);
  if (required <= 0) {
    return {};
  }

  std::string out(static_cast<std::size_t>(required), '\0');
  const int written = WideCharToMultiByte(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), out.data(), required, nullptr, nullptr);
  if (written != required) {
    return {};
  }

  return out;
}

} // namespace ks::configurator
