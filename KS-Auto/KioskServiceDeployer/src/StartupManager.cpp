#include "StartupManager.h"

#include <Windows.h>
#include <comdef.h>
#include <taskschd.h>

#include <algorithm>
#include <cwctype>
#include <filesystem>
#include <string>

#pragma comment(lib, "taskschd.lib")
#pragma comment(lib, "comsuppw.lib")

namespace ks::installer {

namespace {

constexpr wchar_t kTaskAuthor[] = L"KioskServiceInstaller";
constexpr wchar_t kTaskDescription[] = L"Start the Gym Kiosk Service tray at user logon.";
constexpr wchar_t kLogonTriggerId[] = L"KioskServiceLogonTrigger";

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

std::string HResultToString(HRESULT hr) {
  _com_error err(hr);
  std::wstring wide = err.ErrorMessage();
  return WideToUtf8(wide) + " (0x" + std::to_string(static_cast<unsigned long>(hr)) + ")";
}

void SafeRelease(IUnknown* ptr) {
  if (ptr != nullptr) {
    ptr->Release();
  }
}

std::wstring BuildCommand(const std::wstring& executable, const std::wstring& arguments) {
  std::wstring cmd = L"\"" + executable + L"\"";
  if (!arguments.empty()) {
    cmd.push_back(L' ');
    cmd.append(arguments);
  }
  return cmd;
}

bool EndsWithNoCase(const std::wstring& value, const std::wstring& suffix) {
  if (value.size() < suffix.size()) {
    return false;
  }
  return std::equal(suffix.rbegin(), suffix.rend(), value.rbegin(), [](wchar_t a, wchar_t b) {
    return std::towlower(a) == std::towlower(b);
  });
}

// The tray task is `cmd.exe /c "<installDir>\scripts\start-kiosk-tray.bat"`. Task Scheduler
// starts actions in System32 unless told otherwise; run the launcher from its own folder.
std::wstring WorkingDirectoryFromArguments(const std::wstring& arguments) {
  std::size_t searchFrom = 0;
  while (searchFrom < arguments.size()) {
    const std::size_t open = arguments.find(L'"', searchFrom);
    if (open == std::wstring::npos) {
      return {};
    }
    const std::size_t close = arguments.find(L'"', open + 1);
    if (close == std::wstring::npos) {
      return {};
    }

    const std::wstring quoted = arguments.substr(open + 1, close - open - 1);
    if (EndsWithNoCase(quoted, L".bat")) {
      return std::filesystem::path(quoted).parent_path().wstring();
    }
    searchFrom = close + 1;
  }
  return {};
}

} // namespace

bool StartupManager::CreateLogonTask(
    const std::wstring& taskName,
    const std::wstring& executable,
    const std::wstring& arguments,
    std::string& error) const {
  HRESULT hr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
  const bool comInitialized = SUCCEEDED(hr);
  if (FAILED(hr) && hr != RPC_E_CHANGED_MODE) {
    error = "CoInitializeEx failed: " + HResultToString(hr);
    return false;
  }

  ITaskService* taskService = nullptr;
  hr = CoCreateInstance(CLSID_TaskScheduler, nullptr, CLSCTX_INPROC_SERVER, IID_ITaskService, reinterpret_cast<void**>(&taskService));
  if (FAILED(hr)) {
    if (comInitialized) {
      CoUninitialize();
    }
    error = "CoCreateInstance(ITaskService) failed: " + HResultToString(hr);
    return false;
  }

  VARIANT empty;
  VariantInit(&empty);

  hr = taskService->Connect(empty, empty, empty, empty);
  if (FAILED(hr)) {
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "ITaskService::Connect failed: " + HResultToString(hr);
    return false;
  }

  ITaskFolder* rootFolder = nullptr;
  hr = taskService->GetFolder(_bstr_t(L"\\"), &rootFolder);
  if (FAILED(hr)) {
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "GetFolder('\\') failed: " + HResultToString(hr);
    return false;
  }

  ITaskDefinition* taskDefinition = nullptr;
  hr = taskService->NewTask(0, &taskDefinition);
  if (FAILED(hr)) {
    SafeRelease(rootFolder);
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "NewTask failed: " + HResultToString(hr);
    return false;
  }

  IRegistrationInfo* registrationInfo = nullptr;
  hr = taskDefinition->get_RegistrationInfo(&registrationInfo);
  if (SUCCEEDED(hr)) {
    registrationInfo->put_Author(_bstr_t(kTaskAuthor));
    registrationInfo->put_Description(_bstr_t(kTaskDescription));
  }
  SafeRelease(registrationInfo);

  IPrincipal* principal = nullptr;
  hr = taskDefinition->get_Principal(&principal);
  if (SUCCEEDED(hr)) {
    principal->put_LogonType(TASK_LOGON_INTERACTIVE_TOKEN);
    // Tray process must run in the interactive user context so the icon is visible in Explorer.
    principal->put_RunLevel(TASK_RUNLEVEL_LUA);
  }
  SafeRelease(principal);

  ITaskSettings* settings = nullptr;
  hr = taskDefinition->get_Settings(&settings);
  if (SUCCEEDED(hr)) {
    settings->put_StartWhenAvailable(VARIANT_TRUE);
    settings->put_AllowDemandStart(VARIANT_TRUE);
    settings->put_Hidden(VARIANT_TRUE);
    settings->put_DisallowStartIfOnBatteries(VARIANT_FALSE);
    settings->put_StopIfGoingOnBatteries(VARIANT_FALSE);
    settings->put_MultipleInstances(TASK_INSTANCES_IGNORE_NEW);
    settings->put_ExecutionTimeLimit(_bstr_t(L"PT0S"));
  }
  SafeRelease(settings);

  ITriggerCollection* triggers = nullptr;
  hr = taskDefinition->get_Triggers(&triggers);
  if (FAILED(hr)) {
    SafeRelease(taskDefinition);
    SafeRelease(rootFolder);
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "get_Triggers failed: " + HResultToString(hr);
    return false;
  }

  ITrigger* trigger = nullptr;
  hr = triggers->Create(TASK_TRIGGER_LOGON, &trigger);
  SafeRelease(triggers);
  if (FAILED(hr)) {
    SafeRelease(taskDefinition);
    SafeRelease(rootFolder);
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "Create(TASK_TRIGGER_LOGON) failed: " + HResultToString(hr);
    return false;
  }

  ILogonTrigger* logonTrigger = nullptr;
  hr = trigger->QueryInterface(IID_ILogonTrigger, reinterpret_cast<void**>(&logonTrigger));
  SafeRelease(trigger);
  if (SUCCEEDED(hr)) {
    logonTrigger->put_Id(_bstr_t(kLogonTriggerId));
  }
  SafeRelease(logonTrigger);

  IActionCollection* actions = nullptr;
  hr = taskDefinition->get_Actions(&actions);
  if (FAILED(hr)) {
    SafeRelease(taskDefinition);
    SafeRelease(rootFolder);
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "get_Actions failed: " + HResultToString(hr);
    return false;
  }

  IAction* action = nullptr;
  hr = actions->Create(TASK_ACTION_EXEC, &action);
  SafeRelease(actions);
  if (FAILED(hr)) {
    SafeRelease(taskDefinition);
    SafeRelease(rootFolder);
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "Create(TASK_ACTION_EXEC) failed: " + HResultToString(hr);
    return false;
  }

  IExecAction* execAction = nullptr;
  hr = action->QueryInterface(IID_IExecAction, reinterpret_cast<void**>(&execAction));
  SafeRelease(action);
  if (FAILED(hr)) {
    SafeRelease(taskDefinition);
    SafeRelease(rootFolder);
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "QueryInterface(IExecAction) failed: " + HResultToString(hr);
    return false;
  }

  execAction->put_Path(_bstr_t(executable.c_str()));
  execAction->put_Arguments(_bstr_t(arguments.c_str()));
  const std::wstring workingDirectory = WorkingDirectoryFromArguments(arguments);
  if (!workingDirectory.empty()) {
    execAction->put_WorkingDirectory(_bstr_t(workingDirectory.c_str()));
  }
  SafeRelease(execAction);

  IRegisteredTask* registeredTask = nullptr;
  hr = rootFolder->RegisterTaskDefinition(
      _bstr_t(taskName.c_str()),
      taskDefinition,
      TASK_CREATE_OR_UPDATE,
      _variant_t(),
      _variant_t(L""),
      TASK_LOGON_INTERACTIVE_TOKEN,
      _variant_t(L""),
      &registeredTask);

  SafeRelease(registeredTask);
  SafeRelease(taskDefinition);
  SafeRelease(rootFolder);
  SafeRelease(taskService);

  if (comInitialized) {
    CoUninitialize();
  }

  if (FAILED(hr)) {
    error = "RegisterTaskDefinition failed: " + HResultToString(hr);
    return false;
  }

  return true;
}

bool StartupManager::DeleteTask(const std::wstring& taskName, std::string& error) const {
  HRESULT hr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
  const bool comInitialized = SUCCEEDED(hr);
  if (FAILED(hr) && hr != RPC_E_CHANGED_MODE) {
    error = "CoInitializeEx failed: " + HResultToString(hr);
    return false;
  }

  ITaskService* taskService = nullptr;
  hr = CoCreateInstance(CLSID_TaskScheduler, nullptr, CLSCTX_INPROC_SERVER, IID_ITaskService, reinterpret_cast<void**>(&taskService));
  if (FAILED(hr)) {
    if (comInitialized) {
      CoUninitialize();
    }
    error = "CoCreateInstance(ITaskService) failed: " + HResultToString(hr);
    return false;
  }

  VARIANT empty;
  VariantInit(&empty);

  hr = taskService->Connect(empty, empty, empty, empty);
  if (FAILED(hr)) {
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "ITaskService::Connect failed: " + HResultToString(hr);
    return false;
  }

  ITaskFolder* rootFolder = nullptr;
  hr = taskService->GetFolder(_bstr_t(L"\\"), &rootFolder);
  if (FAILED(hr)) {
    SafeRelease(taskService);
    if (comInitialized) {
      CoUninitialize();
    }
    error = "GetFolder('\\') failed: " + HResultToString(hr);
    return false;
  }

  hr = rootFolder->DeleteTask(_bstr_t(taskName.c_str()), 0);

  SafeRelease(rootFolder);
  SafeRelease(taskService);
  if (comInitialized) {
    CoUninitialize();
  }

  if (FAILED(hr)) {
    error = "DeleteTask failed: " + HResultToString(hr);
    return false;
  }

  return true;
}

bool StartupManager::UpdateTask(
    const std::wstring& taskName,
    const std::wstring& executable,
    const std::wstring& arguments,
    std::string& error) const {
  return CreateLogonTask(taskName, executable, arguments, error);
}

bool StartupManager::CreateRegistryRunFallback(
    const std::wstring& valueName,
    const std::wstring& executable,
    const std::wstring& arguments,
    std::string& error) const {
  HKEY key = nullptr;
  const LONG openResult = RegCreateKeyExW(
      HKEY_CURRENT_USER,
      L"Software\\Microsoft\\Windows\\CurrentVersion\\Run",
      0,
      nullptr,
      0,
      KEY_SET_VALUE,
      nullptr,
      &key,
      nullptr);

  if (openResult != ERROR_SUCCESS) {
    error = "RegCreateKeyExW failed: " + std::to_string(openResult);
    return false;
  }

  const std::wstring command = BuildCommand(executable, arguments);
  const DWORD bytes = static_cast<DWORD>((command.size() + 1) * sizeof(wchar_t));

  const LONG setResult = RegSetValueExW(
      key,
      valueName.c_str(),
      0,
      REG_SZ,
      reinterpret_cast<const BYTE*>(command.c_str()),
      bytes);

  RegCloseKey(key);

  if (setResult != ERROR_SUCCESS) {
    error = "RegSetValueExW failed: " + std::to_string(setResult);
    return false;
  }

  return true;
}

bool StartupManager::DeleteRegistryRunFallback(const std::wstring& valueName, std::string& error) const {
  HKEY key = nullptr;
  const LONG openResult = RegOpenKeyExW(
      HKEY_CURRENT_USER,
      L"Software\\Microsoft\\Windows\\CurrentVersion\\Run",
      0,
      KEY_SET_VALUE,
      &key);

  if (openResult == ERROR_FILE_NOT_FOUND) {
    return true;
  }

  if (openResult != ERROR_SUCCESS) {
    error = "RegOpenKeyExW failed: " + std::to_string(openResult);
    return false;
  }

  const LONG deleteResult = RegDeleteValueW(key, valueName.c_str());
  RegCloseKey(key);

  if (deleteResult != ERROR_SUCCESS && deleteResult != ERROR_FILE_NOT_FOUND) {
    error = "RegDeleteValueW failed: " + std::to_string(deleteResult);
    return false;
  }

  return true;
}

} // namespace ks::installer
