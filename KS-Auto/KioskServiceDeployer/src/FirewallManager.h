#pragma once

#include "ProcessController.h"

#include <string>

namespace ks::installer {

// Inbound TCP allow rules through `netsh advfirewall firewall`. Rule display names come from
// ComponentCatalog::BuildFirewallRules ("<serviceName> <label> <port>") or from
// MosquittoConfigurator ("Mosquitto MQTT <port>", the same name the manual script uses).
class FirewallManager {
public:
  // netsh advfirewall firewall show rule name="<displayName>" (15000 ms):
  // exists = exit code 0 and stdout does not contain "No rules match".
  [[nodiscard]] bool RuleExists(const std::wstring& displayName, bool& exists, std::string& error) const;

  // Missing rule: add rule name="…" dir=in action=allow protocol=TCP localport=<port> profile=any
  // (created = true). Existing rule: set rule name="…" new localport=<port> (created = false).
  [[nodiscard]] bool EnsureInboundTcpRule(const std::wstring& displayName, int port, bool& created, std::string& error) const;

  // delete rule name="…"; a rule that does not exist counts as deleted.
  [[nodiscard]] bool DeleteRule(const std::wstring& displayName, std::string& error) const;

private:
  ProcessController processController_;
};

} // namespace ks::installer
