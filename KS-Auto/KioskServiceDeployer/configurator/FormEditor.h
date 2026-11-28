#pragma once

#include "GuiState.h"

namespace ks::configurator {

enum class NavigationSection {
  Components = 0,
  Install = 1,
  Fingerprint = 2,
  Relay = 3,
  MqttBroker = 4,
  OfflineDatabase = 5,
  Cloudflare = 6,
  AdvancedEnv = 7,
  PreviewGenerate = 8,
};

[[nodiscard]] const char* NavigationSectionLabel(NavigationSection section);
void RenderFormEditor(GuiState& state, NavigationSection section);

} // namespace ks::configurator
