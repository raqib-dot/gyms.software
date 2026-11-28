#pragma once

#include <cstdint>
#include <string>
#include <vector>

namespace ks::installer::crypto {

using ByteVector = std::vector<std::uint8_t>;

[[nodiscard]] bool ReadBinaryFile(const std::wstring& path, ByteVector& out, std::string& error);
[[nodiscard]] bool WriteBinaryFile(const std::wstring& path, const ByteVector& data, std::string& error);

[[nodiscard]] bool Base64Encode(const ByteVector& input, std::string& output, std::string& error);
[[nodiscard]] bool Base64Decode(const std::string& input, ByteVector& output, std::string& error);

[[nodiscard]] bool GenerateRandomBytes(std::size_t size, ByteVector& output, std::string& error);
[[nodiscard]] bool Sha256(const ByteVector& input, ByteVector& hashOut, std::string& error);
// SHA-256 of a file, read in chunks (the offline app archive is too large to hold in memory);
// lowercase hex.
[[nodiscard]] bool Sha256FileHex(const std::wstring& path, std::string& hexOut, std::string& error);

[[nodiscard]] bool EncryptAes256Gcm(
    const ByteVector& plaintext,
    const ByteVector& key,
    const ByteVector& nonce,
    ByteVector& ciphertextOut,
    ByteVector& tagOut,
    std::string& error);

[[nodiscard]] bool DecryptAes256Gcm(
    const ByteVector& ciphertext,
    const ByteVector& key,
    const ByteVector& nonce,
    const ByteVector& tag,
    ByteVector& plaintextOut,
    std::string& error);

[[nodiscard]] bool GenerateRsaKeyPair(
    std::uint32_t bits,
    ByteVector& publicKeyBlobOut,
    ByteVector& privateKeyBlobOut,
    std::string& error);

[[nodiscard]] bool SignRsaPssSha256(
    const ByteVector& privateKeyBlob,
    const ByteVector& data,
    ByteVector& signatureOut,
    std::string& error);

[[nodiscard]] bool VerifyRsaPssSha256(
    const ByteVector& publicKeyBlob,
    const ByteVector& data,
    const ByteVector& signature,
    std::string& error);

void SecureWipe(ByteVector& buffer);

} // namespace ks::installer::crypto
