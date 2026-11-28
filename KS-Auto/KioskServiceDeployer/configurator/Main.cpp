#include "FormEditor.h"
#include "GenerateDialog.h"
#include "GuiState.h"
#include "JsonEditor.h"
#include "ProductNames.h"
#include "SchemaValidator.h"
#include "Theme.h"

#include "imgui.h"
#include "backends/imgui_impl_glfw.h"
#include "backends/imgui_impl_opengl3.h"
#include "misc/cpp/imgui_stdlib.h"

#include <Windows.h>
#include <commdlg.h>
#include <shellapi.h>
#include <shlobj.h>

#include <GLFW/glfw3.h>

#include <cfloat>
#include <filesystem>
#include <string>

namespace {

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

bool PickOpenJsonFile(std::filesystem::path& outPath) {
  wchar_t buffer[MAX_PATH]{};

  OPENFILENAMEW ofn{};
  ofn.lStructSize = sizeof(ofn);
  ofn.lpstrFilter = L"JSON Files\0*.json\0All Files\0*.*\0";
  ofn.lpstrFile = buffer;
  ofn.nMaxFile = static_cast<DWORD>(std::size(buffer));
  ofn.Flags = OFN_FILEMUSTEXIST | OFN_PATHMUSTEXIST;

  if (!GetOpenFileNameW(&ofn)) {
    return false;
  }

  outPath = buffer;
  return true;
}

bool PickSaveJsonFile(std::filesystem::path& outPath) {
  wchar_t buffer[MAX_PATH]{};

  OPENFILENAMEW ofn{};
  ofn.lStructSize = sizeof(ofn);
  ofn.lpstrFilter = L"JSON Files\0*.json\0All Files\0*.*\0";
  ofn.lpstrFile = buffer;
  ofn.nMaxFile = static_cast<DWORD>(std::size(buffer));
  ofn.Flags = OFN_OVERWRITEPROMPT | OFN_PATHMUSTEXIST;
  ofn.lpstrDefExt = L"json";

  if (!GetSaveFileNameW(&ofn)) {
    return false;
  }

  outPath = buffer;
  return true;
}

bool PickAnyFile(std::filesystem::path& outPath, const wchar_t* filter) {
  wchar_t buffer[MAX_PATH]{};

  OPENFILENAMEW ofn{};
  ofn.lStructSize = sizeof(ofn);
  ofn.lpstrFilter = filter;
  ofn.lpstrFile = buffer;
  ofn.nMaxFile = static_cast<DWORD>(std::size(buffer));
  ofn.Flags = OFN_FILEMUSTEXIST | OFN_PATHMUSTEXIST;

  if (!GetOpenFileNameW(&ofn)) {
    return false;
  }

  outPath = buffer;
  return true;
}

bool PickFolder(std::filesystem::path& outPath) {
  BROWSEINFOW bi{};
  bi.ulFlags = BIF_RETURNONLYFSDIRS | BIF_NEWDIALOGSTYLE;

  PIDLIST_ABSOLUTE pidl = SHBrowseForFolderW(&bi);
  if (pidl == nullptr) {
    return false;
  }

  wchar_t folderPath[MAX_PATH]{};
  const BOOL ok = SHGetPathFromIDListW(pidl, folderPath);
  CoTaskMemFree(pidl);

  if (ok == FALSE) {
    return false;
  }

  outPath = folderPath;
  return true;
}

void SetPerMonitorDpiAwareness() {
  HMODULE user32 = GetModuleHandleW(L"user32.dll");
  if (user32 == nullptr) {
    return;
  }

  using SetDpiAwarenessContextFn = BOOL(WINAPI*)(HANDLE);
  const auto fn = reinterpret_cast<SetDpiAwarenessContextFn>(GetProcAddress(user32, "SetProcessDpiAwarenessContext"));
  if (fn != nullptr) {
    fn(DPI_AWARENESS_CONTEXT_PER_MONITOR_AWARE_V2);
  }
}

constexpr const wchar_t* kExecutableFilter = L"Executable\0*.exe\0All Files\0*.*\0";

enum class PickKind { ExecutableFile, Folder };

constexpr ImVec4 kRequiredColor{0.90f, 0.30f, 0.30f, 1.0f};

// Label on its own line (red * when required, "(optional)" otherwise), then a text box filling
// the row with a "..." picker beside it. `example` is the placeholder for an empty box and is
// repeated under it so the expected format stays visible.
void RenderPathSetting(const char* label, const char* id, std::filesystem::path& value, PickKind kind,
                       const char* example, bool required) {
  ImGui::TextUnformatted(label);
  ImGui::SameLine(0.0f, 4.0f);
  if (required) {
    ImGui::TextColored(kRequiredColor, "*");
  } else {
    ImGui::TextDisabled("(optional)");
  }

  const ImGuiStyle& style = ImGui::GetStyle();
  const float buttonWidth = ImGui::CalcTextSize("...").x + style.FramePadding.x * 2.0f;
  ImGui::SetNextItemWidth(-(buttonWidth + style.ItemSpacing.x));

  std::string text = WideToUtf8(value.wstring());
  const std::string inputId = std::string("##") + id;
  if (ImGui::InputTextWithHint(inputId.c_str(), example, &text)) {
    value = Utf8ToWide(text);
  }

  ImGui::SameLine();
  const std::string buttonId = std::string("...##pick_") + id;
  if (ImGui::Button(buttonId.c_str())) {
    std::filesystem::path picked;
    const bool pickedOk = (kind == PickKind::Folder) ? PickFolder(picked) : PickAnyFile(picked, kExecutableFilter);
    if (pickedOk) {
      value = picked;
    }
  }

  ImGui::TextDisabled("Example: %s", example);
}

// Manifest v3 shape (deploy spec section 2.1), shown under Help > Schema Reference.
constexpr const char* kSchemaReferenceText = R"schema(Manifest v3 (deploy_config.template.json)

schema_version      int     3. Absent = legacy v2 fingerprint-only manifest. Any other value is an error.
install_path        string  Default "C:\GymKioskService". Absolute Windows path.
service_name        string  Default "GymKioskService". Letters, digits, '-' and '_' only, max 64.
auto_start          bool    Default true. false = the service is registered for manual start and not started; no health check.
cloudflared_token   string  "" = no Cloudflare tunnel. cloudflared_key is accepted as a legacy alias (warning).

components
  fingerprint  { enabled: bool (true),
                 sdk: { architecture: "auto" | "x64" | "x86" ("auto"), install: bool (true) } }
  relay        { enabled: bool (true),
                 mosquitto: { install_via_choco: bool (true), configure_listener: bool (true),
                              install_dir: string ("C:\Program Files\mosquitto"),
                              bind_address: string ("0.0.0.0"), firewall_rule: bool (true) } }

firewall     { manage_rules: bool (true) }

env          { shared: { KEY: value }, fingerprint: { KEY: value }, relay: { KEY: value } }
             Values are strings; bool and number are stored as text. A disabled component's group is not written.
             FINGERPRINT_SERVICE_ENABLED and RELAY_GATEWAY_ENABLED come from components.*.enabled; do not set them here.
             Broker port, username and password are env.relay MQTT_PORT, MQTT_USERNAME and MQTT_PASSWORD.

optional_overrides
             npm_registry: string (""), npm_install_timeout_seconds: int (600), choco_install_timeout_seconds: int (1200),
             cloudflared_install_timeout_seconds: int (120), service_startup_delay_seconds: int (2),
             health_check_timeout_seconds: int (60), tray_enabled: bool (true), retire_legacy_fingerprint_service: bool (true)

files        { logicalName: sourcePath }
             Relative source paths resolve from the Repository root; absolute paths are accepted.
             The repository root itself is not a manifest key: set it under Generation Settings.
)schema";

constexpr const char* kDeploymentGuideLines[] = {
  "1. File > Open Template to load a saved manifest, or File > New for the default template.",
  "2. Components: tick Fingerprint scanner and/or Turnstile relay gateway.",
  "3. Fill in the secrets: the engine API key, the gateway token and the broker password (each has a Generate button). "
  "Add a Cloudflare connector token only if the kiosk uses a tunnel.",
  "4. Set Repository root to the folder that contains kiosk-service; the packaged files are read from there. "
  "The Validation panel must show no errors.",
  "5. Click Deploy Packages. The bundle is written to <Output folder>\\Deploy-<service name>-<timestamp>.",
  "6. Give that folder to the gym. They run Install-GymKioskService.bat as Administrator; README-for-gym.txt in the folder lists the steps.",
};

} // namespace

int WINAPI wWinMain(HINSTANCE, HINSTANCE, PWSTR, int) {
  SetPerMonitorDpiAwareness();

  if (!glfwInit()) {
    return 1;
  }

  glfwWindowHint(GLFW_CONTEXT_VERSION_MAJOR, 3);
  glfwWindowHint(GLFW_CONTEXT_VERSION_MINOR, 3);
  glfwWindowHint(GLFW_OPENGL_PROFILE, GLFW_OPENGL_CORE_PROFILE);

  GLFWwindow* window = glfwCreateWindow(1600, 940, "Gym Kiosk Service Configurator", nullptr, nullptr);
  if (window == nullptr) {
    glfwTerminate();
    return 1;
  }

  glfwMakeContextCurrent(window);
  glfwSwapInterval(1);

  IMGUI_CHECKVERSION();
  ImGui::CreateContext();

  ImGuiIO& io = ImGui::GetIO();
  io.ConfigFlags |= ImGuiConfigFlags_NavEnableKeyboard;

  ks::configurator::ApplyConfiguratorTheme();

  ImGui_ImplGlfw_InitForOpenGL(window, true);
  ImGui_ImplOpenGL3_Init("#version 330");

  ks::configurator::GuiState state;
  ks::configurator::GenerateDialog generateDialog;
  ks::configurator::NavigationSection navSection = ks::configurator::NavigationSection::Components;
  bool openSigningConfirmPopup = false;
  bool signingConfirmRegenerate = false;

  while (!glfwWindowShouldClose(window)) {
    glfwPollEvents();

    ImGui_ImplOpenGL3_NewFrame();
    ImGui_ImplGlfw_NewFrame();
    ImGui::NewFrame();

    if (state.validationDirty) {
      state.validationIssues = ks::configurator::SchemaValidator::Validate(state.model, state.repoRootPath);
      state.validationDirty = false;
    }

    if (state.promptGenerateSigningKeys) {
      ImGui::OpenPopup("Signing Keys Required");
      state.promptGenerateSigningKeys = false;
    }

    if (io.KeyCtrl && ImGui::IsKeyPressed(ImGuiKey_Z, false)) {
      if (state.Undo()) {
        state.SetStatus("Undo");
      }
    }
    if (io.KeyCtrl && ImGui::IsKeyPressed(ImGuiKey_Y, false)) {
      if (state.Redo()) {
        state.SetStatus("Redo");
      }
    }

    if (ImGui::BeginMainMenuBar()) {
      if (ImGui::BeginMenu("File")) {
        if (ImGui::MenuItem("New")) {
          state.ResetToTemplate();
          state.currentFilePath.clear();
          state.SetStatus("Loaded default kiosk template.");
        }

        if (ImGui::MenuItem("Load Example Template")) {
          state.ResetToTemplate();
          state.currentFilePath.clear();
          state.SetStatus("Loaded the example template. Placeholders only; fill in the secrets before deploying.");
        }

        if (ImGui::MenuItem("Open Template")) {
          std::filesystem::path path;
          if (PickOpenJsonFile(path)) {
            std::string error;
            if (!state.LoadTemplateFromFile(path, error)) {
              state.SetStatus(error);
            } else {
              state.SetStatus("Opened template: " + WideToUtf8(path.wstring()));
            }
          }
        }

        if (ImGui::MenuItem("Save Template")) {
          std::filesystem::path savePath = state.currentFilePath;
          if (savePath.empty()) {
            PickSaveJsonFile(savePath);
          }

          if (!savePath.empty()) {
            std::string error;
            if (!state.SaveTemplateToFile(savePath, error)) {
              state.SetStatus(error);
            } else {
              state.currentFilePath = savePath;
              state.AddRecentFile(savePath);
              state.SetStatus("Saved template: " + WideToUtf8(savePath.wstring()));
            }
          }
        }

        if (ImGui::BeginMenu("Recent")) {
          for (const auto& recent : state.recentFiles) {
            const std::string recentLabel = WideToUtf8(recent.wstring());
            if (ImGui::MenuItem(recentLabel.c_str())) {
              std::string error;
              if (!state.LoadTemplateFromFile(recent, error)) {
                state.SetStatus(error);
              } else {
                state.SetStatus("Opened template: " + recentLabel);
              }
            }
          }
          ImGui::EndMenu();
        }

        ImGui::EndMenu();
      }

      if (ImGui::BeginMenu("Tools")) {
        if (ImGui::MenuItem("Validate Template")) {
          state.validationIssues = ks::configurator::SchemaValidator::Validate(state.model, state.repoRootPath);
          state.validationDirty = false;
          state.SetStatus("Validation finished. See the Validation panel.");
        }

        if (ImGui::MenuItem("Clear Secrets")) {
          state.ClearSecrets();
          state.SetStatus("Secrets replaced with placeholders. Fill them in again before deploying.");
        }

        if (ImGui::MenuItem("Export Installer Binary")) {
          std::filesystem::path folder;
          if (PickFolder(folder)) {
            std::error_code ec;
            const auto target = folder / ks::installer::product::kInstallerExecutable;
            std::filesystem::copy_file(state.genericInstallerPath, target, std::filesystem::copy_options::overwrite_existing, ec);
            if (ec) {
              state.SetStatus("Export failed: " + ec.message());
            } else {
              state.SetStatus("Exported installer to: " + WideToUtf8(target.wstring()));
            }
          }
        }

        ImGui::EndMenu();
      }

      if (ImGui::BeginMenu("Help")) {
        if (ImGui::MenuItem("Schema Reference")) {
          state.showSchemaReference = !state.showSchemaReference;
        }
        if (ImGui::MenuItem("Deployment Guide")) {
          state.showDeploymentGuide = !state.showDeploymentGuide;
        }
        ImGui::EndMenu();
      }

      ImGui::EndMainMenuBar();
    }

    ImGui::SetNextWindowPos(ImVec2(10.0f, 30.0f), ImGuiCond_Always);
    ImGui::SetNextWindowSize(ImVec2(280.0f, 740.0f), ImGuiCond_Always);
    ImGui::Begin("Navigation", nullptr,
        ImGuiWindowFlags_NoMove | ImGuiWindowFlags_NoResize | ImGuiWindowFlags_NoCollapse);
    ImGui::TextUnformatted("Sections");
    ImGui::Separator();

    for (int i = 0; i <= static_cast<int>(ks::configurator::NavigationSection::PreviewGenerate); ++i) {
      const auto section = static_cast<ks::configurator::NavigationSection>(i);
      if (ImGui::Selectable(ks::configurator::NavigationSectionLabel(section), navSection == section)) {
        navSection = section;
      }
    }

    ImGui::Spacing();
    ImGui::Separator();
    ImGui::TextUnformatted("Generation Settings");

    RenderPathSetting("Installer binary", "installer", state.genericInstallerPath, PickKind::ExecutableFile,
                      "C:\\gym-software\\KS-Auto\\KioskServiceDeployer\\build\\Release\\KioskServiceInstaller.exe", true);
    RenderPathSetting("Repository root", "repo_root", state.repoRootPath, PickKind::Folder,
                      "C:\\gym-software (the checkout that contains kiosk-service and KS-Auto)", true);
    RenderPathSetting("Output folder", "output_root", state.outputRootPath, PickKind::Folder,
                      "C:\\gym-software\\KS-Auto\\KioskServiceDeployer\\deploy-output", true);

    ImGui::TextUnformatted("Encryption key");
    ImGui::SameLine(0.0f, 4.0f);
    ImGui::TextDisabled("(optional)");
    ImGui::SetNextItemWidth(-FLT_MIN);
    ImGui::InputTextWithHint("##encryption_key", "44 base64 characters (32 random bytes)", &state.encryptionKeyBase64,
        state.showSecrets ? ImGuiInputTextFlags_None : ImGuiInputTextFlags_Password);
    ImGui::TextDisabled("Example: 44 base64 characters. Blank = a new random key for each bundle.");
    ImGui::Checkbox("Zip the bundle folder", &state.autoZipOutput);

    ImGui::Spacing();
    ImGui::Separator();
    ImGui::TextUnformatted("Deployment Package");
    ImGui::TextWrapped("Builds the signed bundle from the current template.");
    generateDialog.RenderEmbeddedAction(state, ImVec2(-1.0f, 42.0f));

    ImGui::Spacing();
    if (ImGui::CollapsingHeader("Cryptographic Settings")) {
      ImGui::TextUnformatted("Current Signing Key");

      if (state.signingKeyActive && !state.signingKeyExpired) {
        ImGui::TextColored(ImVec4(0.20f, 0.85f, 0.40f, 1.0f), "Status: Active");
      } else if (state.signingKeyActive && state.signingKeyExpired) {
        ImGui::TextColored(ImVec4(0.95f, 0.80f, 0.30f, 1.0f), "Status: Expired");
      } else {
        ImGui::TextColored(ImVec4(0.95f, 0.35f, 0.35f, 1.0f), "Status: None");
      }

      ImGui::TextWrapped("Public Key Fingerprint (SHA-256): %s", state.signingKeyFingerprint.empty() ? "N/A" : state.signingKeyFingerprint.c_str());
      ImGui::SameLine();
      if (ImGui::Button("Copy Fingerprint") && !state.signingKeyFingerprint.empty()) {
        ImGui::SetClipboardText(state.signingKeyFingerprint.c_str());
      }

      ImGui::TextWrapped("Private Key Location: %s", state.GetMaskedPrivateKeyPath().c_str());

      if (ImGui::Button("Generate New Signing Key Pair")) {
        signingConfirmRegenerate = false;
        openSigningConfirmPopup = true;
      }

      ImGui::SameLine();
      if (ImGui::Button("Regenerate")) {
        signingConfirmRegenerate = true;
        openSigningConfirmPopup = true;
      }

      ImGui::SameLine();
      if (ImGui::Button("Export Public Key")) {
        std::filesystem::path destinationFolder;
        if (PickFolder(destinationFolder)) {
          std::string exportError;
          if (!state.ExportPublicKey(destinationFolder, exportError)) {
            state.SetStatus(exportError);
          } else {
            state.SetStatus("Exported public key to: " + WideToUtf8((destinationFolder / L"config.pub").wstring()));
          }
        }
      }
    }

    ImGui::End();

    if (openSigningConfirmPopup) {
      ImGui::OpenPopup("Confirm Signing Key Generation");
      openSigningConfirmPopup = false;
    }

    if (ImGui::BeginPopupModal("Confirm Signing Key Generation", nullptr, ImGuiWindowFlags_AlwaysAutoResize)) {
      ImGui::TextWrapped("%s", signingConfirmRegenerate
          ? "Replace the current signing key pair? The old private key is overwritten."
          : "Generate a new signing key pair?");
      ImGui::Spacing();

      if (ImGui::Button(signingConfirmRegenerate ? "Regenerate Now" : "Generate Now", ImVec2(160, 0))) {
        std::string keyError;
        if (!state.GenerateSigningKeyPair(signingConfirmRegenerate, keyError)) {
          state.SetStatus("Signing key generation failed: " + keyError);
        } else {
          state.SetStatus("Signing key pair generated.");
        }
        ImGui::CloseCurrentPopup();
      }

      ImGui::SameLine();
      if (ImGui::Button("Cancel", ImVec2(120, 0))) {
        ImGui::CloseCurrentPopup();
      }

      ImGui::EndPopup();
    }

    if (ImGui::BeginPopupModal("Signing Keys Required", nullptr, ImGuiWindowFlags_AlwaysAutoResize)) {
      ImGui::TextWrapped("No signing key pair found. Bundles cannot be built without one. Generate it now?");

      if (ImGui::Button("Generate Signing Keys", ImVec2(190, 0))) {
        std::string keyError;
        if (!state.GenerateSigningKeyPair(false, keyError)) {
          state.SetStatus("Signing key generation failed: " + keyError);
        } else {
          state.SetStatus("Signing key pair generated. Deploy Packages is available.");
        }
        ImGui::CloseCurrentPopup();
      }

      ImGui::SameLine();
      if (ImGui::Button("Later", ImVec2(100, 0))) {
        state.SetStatus("Deploy Packages stays blocked until a signing key pair exists.");
        ImGui::CloseCurrentPopup();
      }

      ImGui::EndPopup();
    }

    ImGui::SetNextWindowPos(ImVec2(300.0f, 30.0f), ImGuiCond_Always);
    ImGui::SetNextWindowSize(ImVec2(1260.0f, 740.0f), ImGuiCond_Always);
    ImGui::Begin("Editor", nullptr,
        ImGuiWindowFlags_NoMove | ImGuiWindowFlags_NoResize | ImGuiWindowFlags_NoCollapse);

    if (ImGui::BeginTabBar("##editor_tabs")) {
      if (ImGui::BeginTabItem("Form View")) {
        ks::configurator::RenderFormEditor(state, navSection);
        ImGui::EndTabItem();
      }

      if (ImGui::BeginTabItem("Raw JSON View")) {
        ks::configurator::RenderJsonEditor(state);
        ImGui::EndTabItem();
      }

      ImGui::EndTabBar();
    }

    ImGui::End();

    ImGui::SetNextWindowPos(ImVec2(300.0f, 780.0f), ImGuiCond_Always);
    ImGui::SetNextWindowSize(ImVec2(1260.0f, 130.0f), ImGuiCond_Always);
    ImGui::Begin("Validation", nullptr, ImGuiWindowFlags_NoResize | ImGuiWindowFlags_NoMove | ImGuiWindowFlags_NoCollapse);

    ImGui::TextUnformatted("Validation");
    ImGui::Separator();

    if (state.validationIssues.empty()) {
      ImGui::TextColored(ImVec4(0.30f, 0.90f, 0.45f, 1.0f), "No issues.");
    } else {
      for (const auto& issue : state.validationIssues) {
        ImVec4 color = ImVec4(0.70f, 0.75f, 0.90f, 1.0f);
        const char* tag = "INFO";
        if (issue.severity == ks::configurator::IssueSeverity::Warning) {
          color = ImVec4(0.95f, 0.80f, 0.30f, 1.0f);
          tag = "WARN";
        } else if (issue.severity == ks::configurator::IssueSeverity::Error) {
          color = ImVec4(0.95f, 0.35f, 0.35f, 1.0f);
          tag = "ERROR";
        }

        ImGui::TextColored(color, "[%s] %s: %s", tag, issue.field.c_str(), issue.message.c_str());
      }
    }

    const auto findings = state.GetSecretScanFindings();
    if (!findings.empty()) {
      ImGui::Separator();
      ImGui::TextColored(ImVec4(0.95f, 0.65f, 0.30f, 1.0f), "Secret scan findings:");
      for (const auto& finding : findings) {
        ImGui::BulletText("%s", finding.c_str());
      }
    }

    ImGui::End();

    if (state.showSchemaReference) {
      ImGui::SetNextWindowSize(ImVec2(980.0f, 560.0f), ImGuiCond_FirstUseEver);
      ImGui::Begin("Schema Reference", &state.showSchemaReference, ImGuiWindowFlags_HorizontalScrollbar);
      ImGui::TextUnformatted(kSchemaReferenceText);
      ImGui::End();
    }

    if (state.showDeploymentGuide) {
      ImGui::SetNextWindowSize(ImVec2(640.0f, 380.0f), ImGuiCond_FirstUseEver);
      ImGui::Begin("Deployment Guide", &state.showDeploymentGuide);
      for (const char* line : kDeploymentGuideLines) {
        ImGui::TextWrapped("%s", line);
        ImGui::Spacing();
      }
      ImGui::End();
    }

    generateDialog.Render(state);

    ImGui::SetNextWindowPos(ImVec2(0.0f, ImGui::GetMainViewport()->WorkSize.y - 22.0f), ImGuiCond_Always);
    ImGui::SetNextWindowSize(ImVec2(ImGui::GetMainViewport()->WorkSize.x, 22.0f), ImGuiCond_Always);
    ImGui::Begin("StatusBar", nullptr,
        ImGuiWindowFlags_NoDecoration | ImGuiWindowFlags_NoMove | ImGuiWindowFlags_NoSavedSettings | ImGuiWindowFlags_NoNav);

    const std::string fileLabel = state.currentFilePath.empty() ? "(unsaved template)" : WideToUtf8(state.currentFilePath.wstring());
    ImGui::Text("File: %s", fileLabel.c_str());

    ImGui::SameLine();
    ImGui::Text("| Status: %s", state.GetStatus().c_str());

    ImGui::SameLine();
    if (!state.lastGeneratedOutput.empty()) {
      ImGui::Text("| Last Output: %s", state.lastGeneratedOutput.c_str());
    }

    ImGui::End();

    ImGui::Render();

    int displayW = 0;
    int displayH = 0;
    glfwGetFramebufferSize(window, &displayW, &displayH);
    glViewport(0, 0, displayW, displayH);
    glClearColor(0.07f, 0.08f, 0.10f, 1.0f);
    glClear(GL_COLOR_BUFFER_BIT);
    ImGui_ImplOpenGL3_RenderDrawData(ImGui::GetDrawData());

    glfwSwapBuffers(window);
  }

  state.SaveRecentFiles();

  ImGui_ImplOpenGL3_Shutdown();
  ImGui_ImplGlfw_Shutdown();
  ImGui::DestroyContext();

  glfwDestroyWindow(window);
  glfwTerminate();

  return 0;
}
