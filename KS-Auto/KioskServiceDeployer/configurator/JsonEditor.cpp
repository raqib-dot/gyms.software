#include "JsonEditor.h"

#include "imgui.h"
#include "misc/cpp/imgui_stdlib.h"

namespace ks::configurator {

void RenderJsonEditor(GuiState& state) {
  ImGui::TextUnformatted("Raw JSON View");
  ImGui::Separator();

  if (ImGui::Button("Apply JSON to Form")) {
    std::string error;
    if (!state.ApplyRawJsonToModel(error)) {
      state.SetStatus(error);
    } else {
      state.SetStatus("Raw JSON applied successfully.");
    }
  }

  ImGui::SameLine();
  if (ImGui::Button("Format JSON")) {
    std::string error;
    if (!state.ApplyRawJsonToModel(error)) {
      state.SetStatus(error);
    } else {
      state.RefreshRawJsonFromModel();
      state.SetStatus("JSON formatted.");
    }
  }

  ImGui::SameLine();
  if (ImGui::Button("Sync From Form")) {
    state.RefreshRawJsonFromModel();
    state.SetStatus("Raw JSON refreshed from Form View.");
  }

  ImGui::Spacing();

  const ImVec2 size = ImVec2(-1.0f, -1.0f);
  if (ImGui::InputTextMultiline("##raw_json_editor", &state.rawJsonText, size, ImGuiInputTextFlags_AllowTabInput)) {
    state.validationDirty = true;
  }
}

} // namespace ks::configurator
