#pragma once

#include "GuiState.h"

#include <atomic>
#include <filesystem>
#include <mutex>
#include <string>
#include <thread>
#include <vector>

struct ImVec2;

namespace ks::configurator {

class GenerateDialog {
public:
  GenerateDialog() = default;
  ~GenerateDialog();

  void RenderEmbeddedAction(GuiState& state, const ImVec2& buttonSize);
  void Render(GuiState& state);

private:
  struct GenerationRequest {
    nlohmann::json model;
    std::filesystem::path genericInstallerPath;
    std::filesystem::path signingPrivateKeyPath;
    std::filesystem::path signingPublicKeyPath;
    std::filesystem::path outputRootPath;
    std::filesystem::path repoRootPath;
    std::string encryptionKeyBase64;
    bool autoZipOutput{false};
  };

  void HandleGenerateRequest(GuiState& state);
  void BlockGeneration(GuiState& state, std::string status, std::string error, std::string logLine);
  void StartGeneration(const GuiState& state);
  void RunGeneration(GenerationRequest request);

  void AppendLog(std::string line);
  [[nodiscard]] std::vector<std::string> SnapshotLogs() const;

  [[nodiscard]] static std::wstring Utf8ToWide(const std::string& input);
  [[nodiscard]] static std::string WideToUtf8(const std::wstring& input);

  std::thread worker_;

  mutable std::mutex mutex_;
  std::vector<std::string> logs_;
  std::filesystem::path outputFolder_;
  std::string finalError_;

  std::atomic<bool> running_{false};
  std::atomic<bool> completed_{false};
  std::atomic<bool> success_{false};
  bool openPopup_{false};
  bool appliedResultToState_{false};
};

} // namespace ks::configurator
