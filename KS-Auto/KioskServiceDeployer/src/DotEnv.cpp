#include "DotEnv.h"

namespace ks::installer::dotenv {

namespace {

constexpr const char* kWhitespace = " \t\r\n\v\f";

std::string_view TrimView(std::string_view text) {
  const auto first = text.find_first_not_of(kWhitespace);
  if (first == std::string_view::npos) {
    return {};
  }
  const auto last = text.find_last_not_of(kWhitespace);
  return text.substr(first, last - first + 1);
}

bool IsWhitespace(char ch) {
  return ch == ' ' || ch == '\t' || ch == '\r' || ch == '\n' || ch == '\v' || ch == '\f';
}

// env.mjs unquote(): strip one pair of matching quotes when the value both starts and ends with it.
std::string Unquote(std::string_view value) {
  if (!value.empty()
      && ((value.front() == '"' && value.back() == '"') || (value.front() == '\'' && value.back() == '\''))) {
    if (value.size() == 1) {
      return {};
    }
    return std::string(value.substr(1, value.size() - 2));
  }
  return std::string(value);
}

void ParseLine(std::string_view line, EnvMap& out) {
  const std::string_view trimmed = TrimView(line);
  if (trimmed.empty() || trimmed.front() == '#') {
    return;
  }

  const auto separator = trimmed.find('=');
  if (separator == std::string_view::npos || separator == 0) {
    return;
  }

  const std::string_view key = TrimView(trimmed.substr(0, separator));
  if (!IsValidKey(key)) {
    return;
  }

  const std::string value = Unquote(TrimView(trimmed.substr(separator + 1)));
  out.emplace(std::string(key), value);   // first duplicate wins
}

} // namespace

EnvMap Parse(std::string_view text) {
  EnvMap out;

  // JS trim() strips U+FEFF from the first line; do the same for a UTF-8 BOM.
  if (text.size() >= 3
      && static_cast<unsigned char>(text[0]) == 0xEF
      && static_cast<unsigned char>(text[1]) == 0xBB
      && static_cast<unsigned char>(text[2]) == 0xBF) {
    text.remove_prefix(3);
  }

  std::size_t position = 0;
  while (position <= text.size()) {
    const auto newline = text.find('\n', position);
    std::string_view line = newline == std::string_view::npos
        ? text.substr(position)
        : text.substr(position, newline - position);
    if (!line.empty() && line.back() == '\r') {
      line.remove_suffix(1);
    }
    ParseLine(line, out);
    if (newline == std::string_view::npos) {
      break;
    }
    position = newline + 1;
  }

  return out;
}

bool IsValidKey(std::string_view key) {
  if (key.empty()) {
    return false;
  }
  const char first = key.front();
  const bool firstOk = (first >= 'A' && first <= 'Z') || (first >= 'a' && first <= 'z') || first == '_';
  if (!firstOk) {
    return false;
  }
  for (const char ch : key.substr(1)) {
    const bool ok = (ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z') || (ch >= '0' && ch <= '9') || ch == '_';
    if (!ok) {
      return false;
    }
  }
  return true;
}

bool FormatLine(const std::string& key, const std::string& value, std::string& lineOut, std::string& error) {
  if (!IsValidKey(key)) {
    error = "Env key '" + key + "' is not a valid variable name.";
    return false;
  }

  if (value.find('\r') != std::string::npos || value.find('\n') != std::string::npos) {
    error = "Env value for '" + key + "' contains a line break; .env cannot store it.";
    return false;
  }

  if (value.empty()) {
    lineOut = key + "=";
    return true;
  }

  const bool needsQuotes = IsWhitespace(value.front())
      || IsWhitespace(value.back())
      || value.front() == '"'
      || value.front() == '\'';

  if (!needsQuotes) {
    lineOut = key + "=" + value;
    return true;
  }

  if (value.find('"') != std::string::npos) {
    error = "Env value for '" + key + "' cannot be quoted because it contains a double quote.";
    return false;
  }

  lineOut = key + "=\"" + value + "\"";
  return true;
}

} // namespace ks::installer::dotenv
