#include "BundleBuilder.h"
#include "ConfigPackageManager.h"
#include "CryptoUtils.h"
#include "FileManager.h"
#include "ManifestLoader.h"
#include "ProductNames.h"
#include "ValidationIssue.h"

#include <Windows.h>

#include <algorithm>
#include <chrono>
#include <ctime>
#include <exception>
#include <filesystem>
#include <fstream>
#include <iostream>
#include <iterator>
#include <nlohmann/json.hpp>
#include <optional>
#include <string>
#include <vector>

using ks::installer::BundleBuilder;
using ks::installer::BundleRequest;
using ks::installer::IssueSeverity;
using ks::installer::ManifestParseResult;
using ks::installer::ValidationIssue;
using ks::installer::crypto::ByteVector;

namespace crypto = ks::installer::crypto;
namespace product = ks::installer::product;

namespace {

constexpr int kExitOk = 0;
constexpr int kExitFailure = 1;

std::string WideToUtf8(const std::wstring& input) {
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

std::wstring Utf8ToWide(const std::string& input) {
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

std::string PathUtf8(const std::filesystem::path& path) {
  return WideToUtf8(path.wstring());
}

std::wstring GetArgValue(const std::vector<std::wstring>& args, const std::wstring& key, const std::wstring& fallback = L"") {
  for (std::size_t i = 0; i < args.size(); ++i) {
    if (args[i] == key && (i + 1) < args.size()) {
      return args[i + 1];
    }
  }
  return fallback;
}

bool HasArg(const std::vector<std::wstring>& args, const std::wstring& key) {
  return std::find(args.begin(), args.end(), key) != args.end();
}

bool ReadJson(const std::filesystem::path& path, nlohmann::json& out, std::string& error) {
  std::ifstream in(path, std::ios::binary);
  if (!in.is_open()) {
    error = "Unable to open manifest file: " + PathUtf8(path);
    return false;
  }

  const std::string text((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  try {
    out = nlohmann::json::parse(text, nullptr, true, true);
  } catch (const std::exception& ex) {
    error = std::string("Manifest parse failed: ") + ex.what();
    return false;
  }
  return true;
}

std::filesystem::path ExecutableDirectory() {
  wchar_t exePath[MAX_PATH]{};
  const DWORD exeLen = GetModuleFileNameW(nullptr, exePath, static_cast<DWORD>(std::size(exePath)));
  if (exeLen == 0 || exeLen >= std::size(exePath)) {
    return {};
  }
  return std::filesystem::path(std::wstring(exePath, exeLen)).parent_path();
}

std::string TimestampForFolder() {
  const std::time_t now = std::chrono::system_clock::to_time_t(std::chrono::system_clock::now());
  std::tm local{};
  localtime_s(&local, &now);
  char buffer[32]{};
  std::strftime(buffer, sizeof(buffer), "%Y-%m-%d_%H%M%S", &local);
  return buffer;
}

std::string SanitizeFolderName(const std::string& name) {
  std::string out;
  out.reserve(name.size());
  for (const char ch : name) {
    const bool keep = (ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z') || (ch >= '0' && ch <= '9') || ch == '-' || ch == '_' || ch == '.';
    out.push_back(keep ? ch : '_');
  }
  return out.empty() ? std::string(product::kServiceNameDefaultUtf8) : out;
}

void PrintUsage() {
  std::cerr
      << "KioskServiceConfigurator usage:\n"
      << "  KioskServiceConfigurator --manifest <file.json> [--output-dir <dir>] [--repo-root <dir>]\n"
      << "                           [--installer <KioskServiceInstaller.exe>] [--private-key <file>] [--public-key <file>]\n"
      << "                           [--key-b64 <base64 32 bytes>] [--generate-keys] [--zip] [--no-key-file]\n"
      << "                           [--hub-app <offline-app.zip>]\n"
      << "\n"
      << "Defaults: --output-dir ./deploy-output/Deploy-<service_name>-<timestamp>, --repo-root found from the\n"
      << "manifest folder / current folder / exe folder (needs kiosk-service/package.json), --installer\n"
      << "<exe dir>\\KioskServiceInstaller.exe, --private-key signing.private, --public-key signing.public.\n"
      << "The encryption key comes from --key-b64, then " << WideToUtf8(product::kPackageKeyEnvVar) << ", else a new random key.\n"
      << "--hub-app is only read when components.database is enabled; default: offline-app.zip beside the installer,\n"
      << "then <repo-root>\\KS-Auto\\KioskServiceDeployer\\build\\offline-app.zip (scripts\\Build-OfflineApp.ps1 writes it).\n";
}

void PrintIssue(const ValidationIssue& issue) {
  const std::string location = issue.field.empty() ? std::string() : issue.field + ": ";
  switch (issue.severity) {
    case IssueSeverity::Error:
      std::cerr << "[ERROR] " << location << issue.message << "\n";
      break;
    case IssueSeverity::Warning:
      std::cout << "[WARN] " << location << issue.message << "\n";
      break;
    case IssueSeverity::Info:
    default:
      std::cout << "[INFO] " << location << issue.message << "\n";
      break;
  }
}

bool LoadOrCreateSigningKeys(
    const std::filesystem::path& privateKeyPath,
    const std::filesystem::path& publicKeyPath,
    bool forceGenerate,
    ByteVector& privateKeyBlob,
    ByteVector& publicKeyBlob,
    std::string& error) {
  const bool privateExists = std::filesystem::exists(privateKeyPath);
  const bool publicExists = std::filesystem::exists(publicKeyPath);

  if (!forceGenerate && privateExists && publicExists) {
    if (!crypto::ReadBinaryFile(privateKeyPath.wstring(), privateKeyBlob, error)) {
      error = "Failed reading private key " + PathUtf8(privateKeyPath) + ": " + error;
      return false;
    }
    if (!crypto::ReadBinaryFile(publicKeyPath.wstring(), publicKeyBlob, error)) {
      error = "Failed reading public key " + PathUtf8(publicKeyPath) + ": " + error;
      return false;
    }
    std::cout << "Using signing keys " << PathUtf8(privateKeyPath) << " / " << PathUtf8(publicKeyPath) << "\n";
    return true;
  }

  if (!forceGenerate && privateExists && !publicExists) {
    error = "Public key " + PathUtf8(publicKeyPath) + " is missing but the private key exists. Pass --generate-keys to create a new pair (this replaces the private key).";
    return false;
  }

  if (!crypto::GenerateRsaKeyPair(3072, publicKeyBlob, privateKeyBlob, error)) {
    error = "Key generation failed: " + error;
    return false;
  }
  if (!crypto::WriteBinaryFile(privateKeyPath.wstring(), privateKeyBlob, error)) {
    error = "Failed writing private key " + PathUtf8(privateKeyPath) + ": " + error;
    return false;
  }
  {
    // Same protection the GUI gives its key directory: whoever holds this file can sign packages the installer trusts.
    std::string aclError;
    if (!ks::installer::FileManager().SetSecureACL(std::filesystem::absolute(privateKeyPath).wstring(), aclError)) {
      std::cout << "[WARN] Could not restrict " << PathUtf8(privateKeyPath) << " to administrators and the current user: " << aclError << "\n";
    }
  }
  if (!crypto::WriteBinaryFile(publicKeyPath.wstring(), publicKeyBlob, error)) {
    error = "Failed writing public key " + PathUtf8(publicKeyPath) + ": " + error;
    return false;
  }
  std::cout << "Generated RSA-3072 signing keys " << PathUtf8(privateKeyPath) << " / " << PathUtf8(publicKeyPath) << "\n";
  return true;
}

bool ResolveEncryptionKey(const std::vector<std::wstring>& args, ByteVector& keyOut, std::string& error) {
  std::string keyB64 = WideToUtf8(GetArgValue(args, L"--key-b64"));
  std::string source = "--key-b64";

  if (keyB64.empty()) {
    wchar_t envBuf[1024]{};
    const DWORD envLen = GetEnvironmentVariableW(product::kPackageKeyEnvVar, envBuf, static_cast<DWORD>(std::size(envBuf)));
    if (envLen > 0 && envLen < std::size(envBuf)) {
      keyB64 = WideToUtf8(std::wstring(envBuf, envLen));
      source = WideToUtf8(product::kPackageKeyEnvVar);
    }
  }

  if (keyB64.empty()) {
    ByteVector generated;
    if (!crypto::GenerateRandomBytes(32, generated, error)) {
      error = "Failed generating the encryption key: " + error;
      return false;
    }
    keyOut = std::move(generated);
    std::cout << "Generated a new random encryption key.\n";
    return true;
  }

  if (!crypto::Base64Decode(keyB64, keyOut, error)) {
    error = "Encryption key from " + source + " is not valid base64: " + error;
    return false;
  }
  if (keyOut.size() != 32) {
    error = "Encryption key from " + source + " must decode to exactly 32 bytes for AES-256-GCM.";
    return false;
  }
  std::cout << "Using encryption key from " << source << ".\n";
  return true;
}

std::vector<std::string> ListBundleFiles(const std::filesystem::path& outputFolder) {
  std::vector<std::string> files;
  std::error_code ec;
  for (std::filesystem::recursive_directory_iterator it(outputFolder, ec), end; !ec && it != end; it.increment(ec)) {
    if (it->is_regular_file(ec)) {
      files.push_back(PathUtf8(std::filesystem::relative(it->path(), outputFolder, ec)));
    }
  }
  std::sort(files.begin(), files.end());
  return files;
}

} // namespace

int wmain(int argc, wchar_t* argv[]) {
  std::vector<std::wstring> args;
  args.reserve(static_cast<std::size_t>(argc));
  for (int i = 0; i < argc; ++i) {
    args.emplace_back(argv[i]);
  }

  const std::wstring manifestArg = GetArgValue(args, L"--manifest");
  if (manifestArg.empty()) {
    PrintUsage();
    return kExitFailure;
  }

  std::error_code ec;
  const std::filesystem::path manifestPath = std::filesystem::absolute(std::filesystem::path(manifestArg), ec);
  const std::filesystem::path exeDir = ExecutableDirectory();
  const std::filesystem::path cwd = std::filesystem::current_path(ec);

  std::string error;
  nlohmann::json manifest;
  if (!ReadJson(manifestPath, manifest, error)) {
    std::cerr << error << "\n";
    return kExitFailure;
  }

  ManifestParseResult parsed;
  if (!ks::installer::ParseManifest(manifest, parsed, error)) {
    std::cerr << "[ERROR] " << error << "\n";
    return kExitFailure;
  }

  bool hasErrors = false;
  for (const ValidationIssue& issue : parsed.issues) {
    PrintIssue(issue);
    hasErrors = hasErrors || issue.severity == IssueSeverity::Error;
  }
  if (hasErrors) {
    std::cerr << "The manifest has errors. Fix them and run the build again.\n";
    return kExitFailure;
  }

  // Legacy flags from the FP configurator.
  std::filesystem::path outputDir(GetArgValue(args, L"--output-dir"));
  const std::wstring legacyOutputPkg = GetArgValue(args, L"--output-pkg");
  if (!legacyOutputPkg.empty()) {
    std::cout << "[WARN] --output-pkg is no longer used; the bundle always contains config.pkg. Its folder is used as --output-dir.\n";
    if (outputDir.empty()) {
      outputDir = std::filesystem::path(legacyOutputPkg).parent_path();
    }
  }
  if (HasArg(args, L"--output-sig")) {
    std::cout << "[WARN] --output-sig is ignored; config.sig is always written next to config.pkg.\n";
  }

  if (outputDir.empty()) {
    const std::string serviceName = parsed.config.serviceName.empty() ? std::string(product::kServiceNameDefaultUtf8) : parsed.config.serviceName;
    outputDir = std::filesystem::path(L"deploy-output") / Utf8ToWide("Deploy-" + SanitizeFolderName(serviceName) + "-" + TimestampForFolder());
  }
  outputDir = std::filesystem::absolute(outputDir, ec);

  std::filesystem::path repoRoot(GetArgValue(args, L"--repo-root"));
  if (repoRoot.empty()) {
    const auto found = BundleBuilder::FindRepoRoot({manifestPath.parent_path(), cwd, exeDir});
    if (!found.has_value()) {
      std::cerr << "Repository root not found (needs kiosk-service/package.json). Pass --repo-root.\n";
      return kExitFailure;
    }
    repoRoot = *found;
  }
  repoRoot = std::filesystem::absolute(repoRoot, ec);
  std::cout << "Repository root: " << PathUtf8(repoRoot) << "\n";

  std::filesystem::path installerPath(GetArgValue(args, L"--installer"));
  if (installerPath.empty()) {
    installerPath = exeDir / product::kInstallerExecutable;
  }

  const std::filesystem::path privateKeyPath(GetArgValue(args, L"--private-key", L"signing.private"));
  const std::filesystem::path publicKeyPath(GetArgValue(args, L"--public-key", L"signing.public"));

  BundleRequest request;
  request.manifest = manifest;
  request.repoRoot = repoRoot;
  request.installerBinary = installerPath;
  request.outputFolder = outputDir;
  request.writeKeyFile = !HasArg(args, L"--no-key-file");
  request.autoZip = HasArg(args, L"--zip");
  request.hubAppArchive = std::filesystem::path(GetArgValue(args, L"--hub-app"));

  if (!LoadOrCreateSigningKeys(privateKeyPath, publicKeyPath, HasArg(args, L"--generate-keys"), request.signingPrivateKey, request.signingPublicKey, error)) {
    std::cerr << error << "\n";
    return kExitFailure;
  }

  if (!ResolveEncryptionKey(args, request.encryptionKey, error)) {
    std::cerr << error << "\n";
    return kExitFailure;
  }

  const BundleBuilder::LogSink sink = [](const std::string& line) {
    std::cout << line << "\n";
  };

  if (!BundleBuilder::Build(request, sink, error)) {
    std::cerr << "Bundle build failed: " << error << "\n";
    return kExitFailure;
  }

  std::cout << "Bundle written to: " << PathUtf8(outputDir) << "\n";
  for (const std::string& file : ListBundleFiles(outputDir)) {
    std::cout << "  " << file << "\n";
  }

  return kExitOk;
}
