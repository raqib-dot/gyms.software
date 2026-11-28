cmake_minimum_required(VERSION 3.24)
project(KioskServiceZeroTouchDeployer VERSION 3.0 LANGUAGES CXX RC)

set(CMAKE_CXX_STANDARD 20)
set(CMAKE_CXX_STANDARD_REQUIRED ON)
set(CMAKE_CXX_EXTENSIONS OFF)

if(MSVC)
  add_compile_options(/W4 /permissive- /EHsc /utf-8)
  add_compile_definitions(UNICODE _UNICODE WIN32_LEAN_AND_MEAN NOMINMAX)
endif()

include(FetchContent)

FetchContent_Declare(
  nlohmann_json
  URL https://github.com/nlohmann/json/releases/download/v3.11.3/json.tar.xz
)
FetchContent_MakeAvailable(nlohmann_json)

# ks_deployer_core: shared by the installer, both configurators and the tests.
set(KS_CORE_SOURCES
  src/BundleBuilder.cpp
  src/ComponentCatalog.cpp
  src/ConfigPackageManager.cpp
  src/CryptoUtils.cpp
  src/DeploymentScripts.cpp
  src/DotEnv.cpp
  src/EnvWriter.cpp
  src/FileManager.cpp
  src/Logger.cpp
  src/ManifestLoader.cpp
  src/OfflineHub.cpp
  src/PackageFileCatalog.cpp
  src/ProcessController.cpp
  src/TrayConfig.cpp
)

set(KS_CORE_HEADERS
  src/BundleBuilder.h
  src/ComponentCatalog.h
  src/ConfigPackageManager.h
  src/CryptoUtils.h
  src/DeploymentScripts.h
  src/DotEnv.h
  src/EnvWriter.h
  src/FileManager.h
  src/Logger.h
  src/ManifestLoader.h
  src/OfflineHub.h
  src/PackageFileCatalog.h
  src/ProcessController.h
  src/ProductNames.h
  src/TrayConfig.h
  src/ValidationIssue.h
)

add_library(ks_deployer_core STATIC
  ${KS_CORE_SOURCES}
  ${KS_CORE_HEADERS}
)

target_include_directories(ks_deployer_core PUBLIC src)

target_link_libraries(ks_deployer_core PUBLIC
  nlohmann_json::nlohmann_json
  bcrypt
  crypt32
  advapi32
  shlwapi
  urlmon
)

# ks_installer_runtime: the install pipeline. Needs WinHTTP (health probes),
# IP Helper (listening-port check) and Winsock (ntohs).
set(KS_INSTALLER_RUNTIME_SOURCES
  src/AppController.cpp
  src/FirewallManager.cpp
  src/HttpProbe.cpp
  src/MosquittoConfigurator.cpp
  src/SetupOrchestrator.cpp
  src/StartupManager.cpp
  src/SystemDetector.cpp
)

set(KS_INSTALLER_RUNTIME_HEADERS
  src/AppController.h
  src/FirewallManager.h
  src/HttpProbe.h
  src/MosquittoConfigurator.h
  src/RestartBackoff.h
  src/SetupOrchestrator.h
  src/StartupManager.h
  src/SystemDetector.h
)

add_library(ks_installer_runtime STATIC
  ${KS_INSTALLER_RUNTIME_SOURCES}
  ${KS_INSTALLER_RUNTIME_HEADERS}
)

target_include_directories(ks_installer_runtime PUBLIC src)

target_link_libraries(ks_installer_runtime PUBLIC
  ks_deployer_core
  nlohmann_json::nlohmann_json
  userenv
  ole32
  oleaut32
  taskschd
  comsuppw
  winhttp
  iphlpapi
  ws2_32
)

add_executable(KioskServiceInstaller WIN32
  src/main.cpp
  resources/installer.rc
)

if(MSVC)
  # The manifest is embedded from installer.rc; keep the linker from adding a second one.
  target_link_options(KioskServiceInstaller PRIVATE /MANIFEST:NO)
endif()

target_include_directories(KioskServiceInstaller PRIVATE src)
target_link_libraries(KioskServiceInstaller PRIVATE ks_installer_runtime)

add_executable(GymKioskServiceHost WIN32
  src/ServiceHost.cpp
  resources/service_host.rc
)

target_include_directories(GymKioskServiceHost PRIVATE src)
target_link_libraries(GymKioskServiceHost PRIVATE
  nlohmann_json::nlohmann_json
  advapi32
)

add_executable(KioskServiceConfigurator
  src/ConfiguratorMain.cpp
)

target_include_directories(KioskServiceConfigurator PRIVATE src)
target_link_libraries(KioskServiceConfigurator PRIVATE ks_deployer_core)

option(BUILD_CONFIGURATOR_GUI "Build the KioskConfigurator GUI (Dear ImGui + GLFW + OpenGL3)" ON)
if(BUILD_CONFIGURATOR_GUI)
  set(GLFW_BUILD_EXAMPLES OFF CACHE BOOL "" FORCE)
  set(GLFW_BUILD_TESTS OFF CACHE BOOL "" FORCE)
  set(GLFW_BUILD_DOCS OFF CACHE BOOL "" FORCE)
  set(GLFW_INSTALL OFF CACHE BOOL "" FORCE)

  FetchContent_Declare(
    glfw
    URL https://github.com/glfw/glfw/archive/refs/tags/3.4.zip
  )
  FetchContent_MakeAvailable(glfw)

  FetchContent_Declare(
    imgui
    URL https://github.com/ocornut/imgui/archive/refs/heads/docking.zip
  )
  FetchContent_MakeAvailable(imgui)

  add_library(imgui STATIC
    ${imgui_SOURCE_DIR}/imgui.cpp
    ${imgui_SOURCE_DIR}/imgui_demo.cpp
    ${imgui_SOURCE_DIR}/imgui_draw.cpp
    ${imgui_SOURCE_DIR}/imgui_tables.cpp
    ${imgui_SOURCE_DIR}/imgui_widgets.cpp
    ${imgui_SOURCE_DIR}/backends/imgui_impl_glfw.cpp
    ${imgui_SOURCE_DIR}/backends/imgui_impl_opengl3.cpp
    ${imgui_SOURCE_DIR}/misc/cpp/imgui_stdlib.cpp
  )

  target_include_directories(imgui PUBLIC
    ${imgui_SOURCE_DIR}
    ${imgui_SOURCE_DIR}/backends
    ${imgui_SOURCE_DIR}/misc/cpp
  )

  target_link_libraries(imgui PUBLIC glfw opengl32)

  add_executable(KioskConfigurator WIN32
    configurator/Main.cpp
    resources/configurator.rc
    configurator/GuiState.cpp
    configurator/FormEditor.cpp
    configurator/JsonEditor.cpp
    configurator/SchemaValidator.cpp
    configurator/GenerateDialog.cpp
    configurator/Theme.cpp
    configurator/Types.h
    configurator/GuiState.h
    configurator/FormEditor.h
    configurator/JsonEditor.h
    configurator/SchemaValidator.h
    configurator/GenerateDialog.h
    configurator/Theme.h
  )

  target_include_directories(KioskConfigurator PRIVATE
    configurator
    src
  )

  target_link_libraries(KioskConfigurator PRIVATE
    imgui
    ks_deployer_core
    comdlg32
    shell32
    ole32
  )
endif()

include(CTest)
if(BUILD_TESTING)
  FetchContent_Declare(
    googletest
    URL https://github.com/google/googletest/archive/refs/tags/v1.14.0.zip
  )
  set(gtest_force_shared_crt ON CACHE BOOL "" FORCE)
  FetchContent_MakeAvailable(googletest)

  add_executable(KioskServiceInstallerTests
    tests/ComponentCatalogTests.cpp
    tests/ConfigPackageManagerTests.cpp
    tests/DeploymentScriptsTests.cpp
    tests/DotEnvTests.cpp
    tests/HttpProbeTests.cpp
    tests/ManifestLoaderTests.cpp
    tests/MosquittoConfiguratorTests.cpp
    tests/OfflineHubTests.cpp
    tests/PackageFileCatalogTests.cpp
    tests/ProcessControllerTests.cpp
    tests/RestartBackoffTests.cpp
    tests/SchemaValidatorTests.cpp
    tests/SystemDetectorTests.cpp
    tests/TrayConfigTests.cpp
    configurator/SchemaValidator.cpp
  )

  # ManifestLoaderTests reads the shipped template and compares it with BuildDefaultManifest().
  target_compile_definitions(KioskServiceInstallerTests PRIVATE
    "KS_TEMPLATE_PATH=\"${CMAKE_SOURCE_DIR}/deploy_config.template.json\""
  )

  target_include_directories(KioskServiceInstallerTests PRIVATE src configurator)
  target_link_libraries(KioskServiceInstallerTests PRIVATE
    GTest::gtest_main
    ks_installer_runtime
    ws2_32
  )

  add_test(NAME KioskServiceInstallerTests COMMAND KioskServiceInstallerTests)
endif()
