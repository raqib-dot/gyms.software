#include "PackageFileCatalog.h"

#include <gtest/gtest.h>

#include <algorithm>
#include <map>
#include <set>
#include <string>
#include <vector>

namespace ks::installer {

namespace {

bool Contains(const std::vector<std::string>& names, const std::string& name) {
  return std::find(names.begin(), names.end(), name) != names.end();
}

bool AnyStartsWith(const std::vector<std::string>& names, const std::string& prefix) {
  return std::any_of(names.begin(), names.end(), [&](const std::string& name) {
    return name.compare(0, prefix.size(), prefix) == 0;
  });
}

const std::map<std::string, bool> kRelayOnly{{"fingerprint", false}, {"relay", true}};
const std::map<std::string, bool> kFingerprintOnly{{"fingerprint", true}, {"relay", false}};
const std::map<std::string, bool> kBoth{{"fingerprint", true}, {"relay", true}};

} // namespace

TEST(PackageFileCatalogTests, RequiredLogicalNames_RelayOnlyExcludesSdkAndAddon) {
  const auto required = RequiredLogicalNames(kRelayOnly);

  EXPECT_FALSE(AnyStartsWith(required, "SDK/"));
  EXPECT_FALSE(Contains(required, "build/Release/dpudd-addon.node"));

  // index.mjs statically imports the fingerprint modules, so they ship even for a relay-only kiosk.
  EXPECT_TRUE(Contains(required, "src/index.mjs"));
  EXPECT_TRUE(Contains(required, "src/relay/gateway.mjs"));
  EXPECT_TRUE(Contains(required, "src/fingerprint/index.mjs"));
  // Same for the database sync: imported by index.mjs, so it ships even when it is switched off.
  EXPECT_TRUE(Contains(required, "src/sync/index.mjs"));
  EXPECT_TRUE(Contains(required, "src/sync/artisan.mjs"));
  EXPECT_TRUE(Contains(required, "GymKioskServiceHost.exe"));
  EXPECT_TRUE(Contains(required, "scripts/tray-kiosk-service.ps1"));
  EXPECT_TRUE(Contains(required, "scripts/start-kiosk-tray.bat"));
  EXPECT_TRUE(Contains(required, "scripts/configure-mosquitto-lan.ps1"));
  EXPECT_TRUE(Contains(required, "images/favicon.ico"));

  // 38 rows minus the addon and the eleven SDK rows.
  EXPECT_EQ(required.size(), 26u);
}

TEST(PackageFileCatalogTests, RequiredLogicalNames_FingerprintIncludesSdk) {
  const auto required = RequiredLogicalNames(kFingerprintOnly);

  EXPECT_EQ(required.size(), 38u);
  EXPECT_TRUE(Contains(required, "build/Release/dpudd-addon.node"));
  EXPECT_TRUE(Contains(required, "SDK/x64/setup.exe"));
  EXPECT_TRUE(Contains(required, "SDK/x64/setup.msi"));
  EXPECT_TRUE(Contains(required, "SDK/x86/setup.msi"));
  EXPECT_TRUE(Contains(required,
      "SDK/x64/ISSetupPrerequisites/{5193621C-1E00-428D-8F59-9220277BE61E}/LumiDvcSvcWin10_x64_v7.0.34450.exe"));

  // Missing keys fall back to the descriptor default (both enabled).
  EXPECT_EQ(RequiredLogicalNames({}).size(), 38u);
  EXPECT_EQ(RequiredLogicalNames(kBoth).size(), 38u);

  const auto& rows = PackagedFiles();
  ASSERT_EQ(rows.size(), 38u);
  std::set<std::string> logicalNames;
  for (const auto& row : rows) {
    EXPECT_TRUE(logicalNames.insert(row.logicalName).second) << "duplicate row " << row.logicalName;
    EXPECT_EQ(row.logicalName, NormalizeLogicalName(row.logicalName));
    EXPECT_FALSE(row.repoRelativePath.empty());
    EXPECT_EQ(row.pinBesideInstaller, row.logicalName == "GymKioskServiceHost.exe");
    if (row.logicalName.compare(0, 4, "SDK/") == 0 || row.logicalName == "build/Release/dpudd-addon.node") {
      ASSERT_TRUE(row.requiredFor.has_value()) << row.logicalName;
      EXPECT_EQ(*row.requiredFor, ComponentId::Fingerprint) << row.logicalName;
    } else {
      EXPECT_FALSE(row.requiredFor.has_value()) << row.logicalName;
    }
  }
  EXPECT_EQ(logicalNames.count("images/favicon-32x32.png"), 1u);
  EXPECT_EQ(logicalNames.count("images/favicon-16x16.png"), 1u);
}

TEST(PackageFileCatalogTests, ServiceFallbackSubsetOfRequired) {
  for (const auto* flags : {&kRelayOnly, &kFingerprintOnly, &kBoth}) {
    const auto required = RequiredLogicalNames(*flags);
    const auto fallback = ServiceFallbackLogicalNames(*flags);

    EXPECT_FALSE(fallback.empty());
    for (const auto& name : fallback) {
      EXPECT_TRUE(Contains(required, name)) << name << " is in the fallback set but not required";
    }

    EXPECT_FALSE(AnyStartsWith(fallback, "SDK/")) << "SDK installers never go to service-fallback";
    EXPECT_TRUE(Contains(fallback, "src/index.mjs"));
    EXPECT_TRUE(Contains(fallback, "GymKioskServiceHost.exe"));

    const bool fingerprintEnabled = flags->at("fingerprint");
    EXPECT_EQ(Contains(fallback, "build/Release/dpudd-addon.node"), fingerprintEnabled);
  }
}

TEST(PackageFileCatalogTests, NormalizeLogicalName_Backslashes) {
  EXPECT_EQ(NormalizeLogicalName("SDK\\x64\\setup.exe"), "SDK/x64/setup.exe");
  EXPECT_EQ(NormalizeLogicalName("src//fingerprint\\\\index.mjs"), "src/fingerprint/index.mjs");
  EXPECT_EQ(NormalizeLogicalName("package.json"), "package.json");
  EXPECT_EQ(NormalizeLogicalName(""), "");
  EXPECT_EQ(NormalizeLogicalName("a/b/c"), "a/b/c");
}

TEST(PackageFileCatalogTests, MissingLogicalNames_ReportsOnlyAbsent) {
  const std::vector<std::string> required{"src/index.mjs", "package.json", "GymKioskServiceHost.exe", "images/favicon.ico"};
  const std::set<std::string> present{"src/index.mjs", "images/favicon.ico"};

  const auto missing = MissingLogicalNames(required, [&](const std::string& name) { return present.count(name) > 0; });

  ASSERT_EQ(missing.size(), 2u);
  EXPECT_EQ(missing[0], "package.json");
  EXPECT_EQ(missing[1], "GymKioskServiceHost.exe");

  EXPECT_TRUE(MissingLogicalNames(required, [](const std::string&) { return true; }).empty());
  EXPECT_EQ(MissingLogicalNames(required, [](const std::string&) { return false; }).size(), required.size());
  EXPECT_TRUE(MissingLogicalNames({}, [](const std::string&) { return false; }).empty());
}

} // namespace ks::installer
