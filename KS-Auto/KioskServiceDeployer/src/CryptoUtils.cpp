#include "CryptoUtils.h"

#include <Windows.h>
#include <bcrypt.h>
#include <wincrypt.h>

#include <filesystem>
#include <fstream>

#pragma comment(lib, "bcrypt.lib")
#pragma comment(lib, "crypt32.lib")

namespace ks::installer::crypto {

namespace {

class ScopedAlg {
public:
  ScopedAlg() = default;
  ~ScopedAlg() {
    if (handle_ != nullptr) {
      BCryptCloseAlgorithmProvider(handle_, 0);
    }
  }

  ScopedAlg(const ScopedAlg&) = delete;
  ScopedAlg& operator=(const ScopedAlg&) = delete;

  [[nodiscard]] BCRYPT_ALG_HANDLE* put() {
    return &handle_;
  }

  [[nodiscard]] BCRYPT_ALG_HANDLE get() const {
    return handle_;
  }

private:
  BCRYPT_ALG_HANDLE handle_{nullptr};
};

class ScopedKey {
public:
  ScopedKey() = default;
  ~ScopedKey() {
    if (handle_ != nullptr) {
      BCryptDestroyKey(handle_);
    }
  }

  ScopedKey(const ScopedKey&) = delete;
  ScopedKey& operator=(const ScopedKey&) = delete;

  [[nodiscard]] BCRYPT_KEY_HANDLE* put() {
    return &handle_;
  }

  [[nodiscard]] BCRYPT_KEY_HANDLE get() const {
    return handle_;
  }

private:
  BCRYPT_KEY_HANDLE handle_{nullptr};
};

std::string NtStatusToString(NTSTATUS status) {
  return "NTSTATUS=0x" + std::to_string(static_cast<unsigned long>(status));
}

bool SetGcmMode(BCRYPT_ALG_HANDLE alg, std::string& error) {
  const NTSTATUS status = BCryptSetProperty(
      alg,
      BCRYPT_CHAINING_MODE,
      reinterpret_cast<PUCHAR>(const_cast<wchar_t*>(BCRYPT_CHAIN_MODE_GCM)),
      static_cast<ULONG>((wcslen(BCRYPT_CHAIN_MODE_GCM) + 1) * sizeof(wchar_t)),
      0);

  if (status < 0) {
    error = "BCryptSetProperty(BCRYPT_CHAINING_MODE) failed: " + NtStatusToString(status);
    return false;
  }
  return true;
}

bool GetAesTagLength(BCRYPT_ALG_HANDLE alg, ULONG& outTagLength, std::string& error) {
  BCRYPT_AUTH_TAG_LENGTHS_STRUCT lengths{};
  ULONG bytes = 0;
  const NTSTATUS status = BCryptGetProperty(
      alg,
      BCRYPT_AUTH_TAG_LENGTH,
      reinterpret_cast<PUCHAR>(&lengths),
      sizeof(lengths),
      &bytes,
      0);

  if (status < 0 || bytes != sizeof(lengths)) {
    error = "BCryptGetProperty(BCRYPT_AUTH_TAG_LENGTH) failed: " + NtStatusToString(status);
    return false;
  }

  outTagLength = lengths.dwMaxLength;
  return true;
}

bool ReadFileBytes(const std::wstring& path, ByteVector& out, std::string& error) {
  std::ifstream in(std::filesystem::path(path), std::ios::binary | std::ios::ate);
  if (!in.is_open()) {
    error = "Unable to open file for read.";
    return false;
  }

  const std::streamsize size = in.tellg();
  if (size < 0) {
    error = "tellg failed.";
    return false;
  }
  in.seekg(0, std::ios::beg);

  out.resize(static_cast<std::size_t>(size));
  if (size > 0) {
    in.read(reinterpret_cast<char*>(out.data()), size);
    if (!in.good()) {
      error = "Failed reading bytes from file.";
      return false;
    }
  }

  return true;
}

bool WriteFileBytes(const std::wstring& path, const ByteVector& data, std::string& error) {
  const std::filesystem::path p(path);
  const std::filesystem::path parent = p.parent_path();
  std::error_code ec;
  if (!parent.empty()) {
    std::filesystem::create_directories(parent, ec);
    if (ec) {
      error = "create_directories failed: " + ec.message();
      return false;
    }
  }

  std::ofstream out(std::filesystem::path(path), std::ios::binary | std::ios::trunc);
  if (!out.is_open()) {
    error = "Unable to open file for write.";
    return false;
  }

  if (!data.empty()) {
    out.write(reinterpret_cast<const char*>(data.data()), static_cast<std::streamsize>(data.size()));
  }
  if (!out.good()) {
    error = "Failed writing binary data.";
    return false;
  }

  return true;
}

} // namespace

bool ReadBinaryFile(const std::wstring& path, ByteVector& out, std::string& error) {
  return ReadFileBytes(path, out, error);
}

bool WriteBinaryFile(const std::wstring& path, const ByteVector& data, std::string& error) {
  return WriteFileBytes(path, data, error);
}

bool Base64Encode(const ByteVector& input, std::string& output, std::string& error) {
  DWORD required = 0;
  if (CryptBinaryToStringA(
          input.data(),
          static_cast<DWORD>(input.size()),
          CRYPT_STRING_BASE64 | CRYPT_STRING_NOCRLF,
          nullptr,
          &required) == FALSE) {
    error = "CryptBinaryToStringA size probe failed.";
    return false;
  }

  output.resize(required);
  if (CryptBinaryToStringA(
          input.data(),
          static_cast<DWORD>(input.size()),
          CRYPT_STRING_BASE64 | CRYPT_STRING_NOCRLF,
          output.data(),
          &required) == FALSE) {
    error = "CryptBinaryToStringA failed.";
    return false;
  }

  if (!output.empty() && output.back() == '\0') {
    output.pop_back();
  }

  return true;
}

bool Base64Decode(const std::string& input, ByteVector& output, std::string& error) {
  DWORD required = 0;
  if (CryptStringToBinaryA(
          input.c_str(),
          static_cast<DWORD>(input.size()),
          CRYPT_STRING_BASE64,
          nullptr,
          &required,
          nullptr,
          nullptr) == FALSE) {
    error = "CryptStringToBinaryA size probe failed.";
    return false;
  }

  output.resize(required);
  if (CryptStringToBinaryA(
          input.c_str(),
          static_cast<DWORD>(input.size()),
          CRYPT_STRING_BASE64,
          output.data(),
          &required,
          nullptr,
          nullptr) == FALSE) {
    error = "CryptStringToBinaryA failed.";
    return false;
  }

  output.resize(required);
  return true;
}

bool GenerateRandomBytes(std::size_t size, ByteVector& output, std::string& error) {
  output.assign(size, 0);
  if (size == 0) {
    return true;
  }

  const NTSTATUS status = BCryptGenRandom(nullptr, output.data(), static_cast<ULONG>(output.size()), BCRYPT_USE_SYSTEM_PREFERRED_RNG);
  if (status < 0) {
    error = "BCryptGenRandom failed: " + NtStatusToString(status);
    return false;
  }

  return true;
}

bool Sha256(const ByteVector& input, ByteVector& hashOut, std::string& error) {
  ScopedAlg alg;
  NTSTATUS status = BCryptOpenAlgorithmProvider(alg.put(), BCRYPT_SHA256_ALGORITHM, nullptr, 0);
  if (status < 0) {
    error = "BCryptOpenAlgorithmProvider(SHA256) failed: " + NtStatusToString(status);
    return false;
  }

  ULONG hashObjectLength = 0;
  ULONG bytes = 0;
  status = BCryptGetProperty(alg.get(), BCRYPT_OBJECT_LENGTH, reinterpret_cast<PUCHAR>(&hashObjectLength), sizeof(hashObjectLength), &bytes, 0);
  if (status < 0) {
    error = "BCryptGetProperty(BCRYPT_OBJECT_LENGTH) failed: " + NtStatusToString(status);
    return false;
  }

  ULONG hashLength = 0;
  status = BCryptGetProperty(alg.get(), BCRYPT_HASH_LENGTH, reinterpret_cast<PUCHAR>(&hashLength), sizeof(hashLength), &bytes, 0);
  if (status < 0) {
    error = "BCryptGetProperty(BCRYPT_HASH_LENGTH) failed: " + NtStatusToString(status);
    return false;
  }

  std::vector<std::uint8_t> hashObject(hashObjectLength);
  BCRYPT_HASH_HANDLE hashHandle = nullptr;

  status = BCryptCreateHash(alg.get(), &hashHandle, hashObject.data(), hashObjectLength, nullptr, 0, 0);
  if (status < 0) {
    error = "BCryptCreateHash failed: " + NtStatusToString(status);
    return false;
  }

  status = BCryptHashData(hashHandle, const_cast<PUCHAR>(input.data()), static_cast<ULONG>(input.size()), 0);
  if (status >= 0) {
    hashOut.assign(hashLength, 0);
    status = BCryptFinishHash(hashHandle, hashOut.data(), hashLength, 0);
  }

  BCryptDestroyHash(hashHandle);

  if (status < 0) {
    error = "SHA-256 hash failed: " + NtStatusToString(status);
    return false;
  }

  return true;
}

bool Sha256FileHex(const std::wstring& path, std::string& hexOut, std::string& error) {
  std::ifstream in(std::filesystem::path(path), std::ios::binary);
  if (!in.is_open()) {
    error = "Unable to open file for hashing.";
    return false;
  }

  ScopedAlg alg;
  NTSTATUS status = BCryptOpenAlgorithmProvider(alg.put(), BCRYPT_SHA256_ALGORITHM, nullptr, 0);
  if (status < 0) {
    error = "BCryptOpenAlgorithmProvider(SHA256) failed: " + NtStatusToString(status);
    return false;
  }

  ULONG hashObjectLength = 0;
  ULONG hashLength = 0;
  ULONG bytes = 0;
  status = BCryptGetProperty(alg.get(), BCRYPT_OBJECT_LENGTH, reinterpret_cast<PUCHAR>(&hashObjectLength), sizeof(hashObjectLength), &bytes, 0);
  if (status >= 0) {
    status = BCryptGetProperty(alg.get(), BCRYPT_HASH_LENGTH, reinterpret_cast<PUCHAR>(&hashLength), sizeof(hashLength), &bytes, 0);
  }
  if (status < 0) {
    error = "BCryptGetProperty failed: " + NtStatusToString(status);
    return false;
  }

  std::vector<std::uint8_t> hashObject(hashObjectLength);
  BCRYPT_HASH_HANDLE hashHandle = nullptr;
  status = BCryptCreateHash(alg.get(), &hashHandle, hashObject.data(), hashObjectLength, nullptr, 0, 0);
  if (status < 0) {
    error = "BCryptCreateHash failed: " + NtStatusToString(status);
    return false;
  }

  std::vector<char> buffer(1 << 20);
  while (status >= 0 && in) {
    in.read(buffer.data(), static_cast<std::streamsize>(buffer.size()));
    const std::streamsize got = in.gcount();
    if (got > 0) {
      status = BCryptHashData(hashHandle, reinterpret_cast<PUCHAR>(buffer.data()), static_cast<ULONG>(got), 0);
    }
  }
  const bool readFailed = in.bad();

  std::vector<std::uint8_t> digest(hashLength, 0);
  if (status >= 0 && !readFailed) {
    status = BCryptFinishHash(hashHandle, digest.data(), hashLength, 0);
  }
  BCryptDestroyHash(hashHandle);

  if (readFailed) {
    error = "Reading the file failed while hashing it.";
    return false;
  }
  if (status < 0) {
    error = "SHA-256 hash failed: " + NtStatusToString(status);
    return false;
  }

  static constexpr char kHex[] = "0123456789abcdef";
  hexOut.clear();
  hexOut.reserve(digest.size() * 2);
  for (const std::uint8_t byte : digest) {
    hexOut.push_back(kHex[byte >> 4]);
    hexOut.push_back(kHex[byte & 0x0F]);
  }
  return true;
}

bool EncryptAes256Gcm(
    const ByteVector& plaintext,
    const ByteVector& key,
    const ByteVector& nonce,
    ByteVector& ciphertextOut,
    ByteVector& tagOut,
    std::string& error) {
  if (key.size() != 32) {
    error = "AES-256-GCM key must be 32 bytes.";
    return false;
  }
  if (nonce.size() != 12) {
    error = "AES-256-GCM nonce must be 12 bytes.";
    return false;
  }

  ScopedAlg alg;
  NTSTATUS status = BCryptOpenAlgorithmProvider(alg.put(), BCRYPT_AES_ALGORITHM, nullptr, 0);
  if (status < 0) {
    error = "BCryptOpenAlgorithmProvider(AES) failed: " + NtStatusToString(status);
    return false;
  }

  if (!SetGcmMode(alg.get(), error)) {
    return false;
  }

  ULONG keyObjLength = 0;
  ULONG bytes = 0;
  status = BCryptGetProperty(alg.get(), BCRYPT_OBJECT_LENGTH, reinterpret_cast<PUCHAR>(&keyObjLength), sizeof(keyObjLength), &bytes, 0);
  if (status < 0) {
    error = "BCryptGetProperty(BCRYPT_OBJECT_LENGTH) failed: " + NtStatusToString(status);
    return false;
  }

  ScopedKey symKey;
  std::vector<std::uint8_t> keyObject(keyObjLength);
  status = BCryptGenerateSymmetricKey(
      alg.get(),
      symKey.put(),
      keyObject.data(),
      keyObjLength,
      const_cast<PUCHAR>(key.data()),
      static_cast<ULONG>(key.size()),
      0);
  if (status < 0) {
    error = "BCryptGenerateSymmetricKey failed: " + NtStatusToString(status);
    return false;
  }

  ULONG tagLength = 0;
  if (!GetAesTagLength(alg.get(), tagLength, error)) {
    return false;
  }
  tagOut.assign(tagLength, 0);

  BCRYPT_AUTHENTICATED_CIPHER_MODE_INFO authInfo;
  BCRYPT_INIT_AUTH_MODE_INFO(authInfo);
  authInfo.pbNonce = const_cast<PUCHAR>(nonce.data());
  authInfo.cbNonce = static_cast<ULONG>(nonce.size());
  authInfo.pbTag = tagOut.data();
  authInfo.cbTag = static_cast<ULONG>(tagOut.size());

  ULONG cipherSize = 0;
  status = BCryptEncrypt(
      symKey.get(),
      const_cast<PUCHAR>(plaintext.data()),
      static_cast<ULONG>(plaintext.size()),
      &authInfo,
      nullptr,
      0,
      nullptr,
      0,
      &cipherSize,
      0);
  if (status < 0) {
    error = "BCryptEncrypt size probe failed: " + NtStatusToString(status);
    return false;
  }

  ciphertextOut.assign(cipherSize, 0);
  status = BCryptEncrypt(
      symKey.get(),
      const_cast<PUCHAR>(plaintext.data()),
      static_cast<ULONG>(plaintext.size()),
      &authInfo,
      nullptr,
      0,
      ciphertextOut.data(),
      static_cast<ULONG>(ciphertextOut.size()),
      &cipherSize,
      0);
  if (status < 0) {
    error = "BCryptEncrypt failed: " + NtStatusToString(status);
    return false;
  }

  ciphertextOut.resize(cipherSize);
  return true;
}

bool DecryptAes256Gcm(
    const ByteVector& ciphertext,
    const ByteVector& key,
    const ByteVector& nonce,
    const ByteVector& tag,
    ByteVector& plaintextOut,
    std::string& error) {
  if (key.size() != 32) {
    error = "AES-256-GCM key must be 32 bytes.";
    return false;
  }
  if (nonce.size() != 12) {
    error = "AES-256-GCM nonce must be 12 bytes.";
    return false;
  }
  if (tag.empty()) {
    error = "AES-256-GCM tag is required.";
    return false;
  }

  ScopedAlg alg;
  NTSTATUS status = BCryptOpenAlgorithmProvider(alg.put(), BCRYPT_AES_ALGORITHM, nullptr, 0);
  if (status < 0) {
    error = "BCryptOpenAlgorithmProvider(AES) failed: " + NtStatusToString(status);
    return false;
  }

  if (!SetGcmMode(alg.get(), error)) {
    return false;
  }

  ULONG keyObjLength = 0;
  ULONG bytes = 0;
  status = BCryptGetProperty(alg.get(), BCRYPT_OBJECT_LENGTH, reinterpret_cast<PUCHAR>(&keyObjLength), sizeof(keyObjLength), &bytes, 0);
  if (status < 0) {
    error = "BCryptGetProperty(BCRYPT_OBJECT_LENGTH) failed: " + NtStatusToString(status);
    return false;
  }

  ScopedKey symKey;
  std::vector<std::uint8_t> keyObject(keyObjLength);
  status = BCryptGenerateSymmetricKey(
      alg.get(),
      symKey.put(),
      keyObject.data(),
      keyObjLength,
      const_cast<PUCHAR>(key.data()),
      static_cast<ULONG>(key.size()),
      0);
  if (status < 0) {
    error = "BCryptGenerateSymmetricKey failed: " + NtStatusToString(status);
    return false;
  }

  BCRYPT_AUTHENTICATED_CIPHER_MODE_INFO authInfo;
  BCRYPT_INIT_AUTH_MODE_INFO(authInfo);
  authInfo.pbNonce = const_cast<PUCHAR>(nonce.data());
  authInfo.cbNonce = static_cast<ULONG>(nonce.size());
  authInfo.pbTag = const_cast<PUCHAR>(tag.data());
  authInfo.cbTag = static_cast<ULONG>(tag.size());

  ULONG plainSize = 0;
  status = BCryptDecrypt(
      symKey.get(),
      const_cast<PUCHAR>(ciphertext.data()),
      static_cast<ULONG>(ciphertext.size()),
      &authInfo,
      nullptr,
      0,
      nullptr,
      0,
      &plainSize,
      0);
  if (status < 0) {
    error = "BCryptDecrypt size probe failed: " + NtStatusToString(status);
    return false;
  }

  plaintextOut.assign(plainSize, 0);
  status = BCryptDecrypt(
      symKey.get(),
      const_cast<PUCHAR>(ciphertext.data()),
      static_cast<ULONG>(ciphertext.size()),
      &authInfo,
      nullptr,
      0,
      plaintextOut.data(),
      static_cast<ULONG>(plaintextOut.size()),
      &plainSize,
      0);
  if (status < 0) {
    error = "BCryptDecrypt failed (auth/tag check included): " + NtStatusToString(status);
    return false;
  }

  plaintextOut.resize(plainSize);
  return true;
}

bool GenerateRsaKeyPair(
    std::uint32_t bits,
    ByteVector& publicKeyBlobOut,
    ByteVector& privateKeyBlobOut,
    std::string& error) {
  if (bits < 2048) {
    error = "RSA key size must be >= 2048 bits.";
    return false;
  }

  ScopedAlg alg;
  NTSTATUS status = BCryptOpenAlgorithmProvider(alg.put(), BCRYPT_RSA_ALGORITHM, nullptr, 0);
  if (status < 0) {
    error = "BCryptOpenAlgorithmProvider(RSA) failed: " + NtStatusToString(status);
    return false;
  }

  ScopedKey key;
  status = BCryptGenerateKeyPair(alg.get(), key.put(), bits, 0);
  if (status < 0) {
    error = "BCryptGenerateKeyPair failed: " + NtStatusToString(status);
    return false;
  }

  status = BCryptFinalizeKeyPair(key.get(), 0);
  if (status < 0) {
    error = "BCryptFinalizeKeyPair failed: " + NtStatusToString(status);
    return false;
  }

  ULONG publicBlobSize = 0;
  status = BCryptExportKey(key.get(), nullptr, BCRYPT_RSAPUBLIC_BLOB, nullptr, 0, &publicBlobSize, 0);
  if (status < 0) {
    error = "BCryptExportKey(public) size probe failed: " + NtStatusToString(status);
    return false;
  }

  publicKeyBlobOut.assign(publicBlobSize, 0);
  status = BCryptExportKey(
      key.get(),
      nullptr,
      BCRYPT_RSAPUBLIC_BLOB,
      publicKeyBlobOut.data(),
      static_cast<ULONG>(publicKeyBlobOut.size()),
      &publicBlobSize,
      0);
  if (status < 0) {
    error = "BCryptExportKey(public) failed: " + NtStatusToString(status);
    return false;
  }
  publicKeyBlobOut.resize(publicBlobSize);

  ULONG privateBlobSize = 0;
  status = BCryptExportKey(key.get(), nullptr, BCRYPT_RSAFULLPRIVATE_BLOB, nullptr, 0, &privateBlobSize, 0);
  if (status < 0) {
    error = "BCryptExportKey(private) size probe failed: " + NtStatusToString(status);
    return false;
  }

  privateKeyBlobOut.assign(privateBlobSize, 0);
  status = BCryptExportKey(
      key.get(),
      nullptr,
      BCRYPT_RSAFULLPRIVATE_BLOB,
      privateKeyBlobOut.data(),
      static_cast<ULONG>(privateKeyBlobOut.size()),
      &privateBlobSize,
      0);
  if (status < 0) {
    error = "BCryptExportKey(private) failed: " + NtStatusToString(status);
    return false;
  }
  privateKeyBlobOut.resize(privateBlobSize);

  return true;
}

bool SignRsaPssSha256(
    const ByteVector& privateKeyBlob,
    const ByteVector& data,
    ByteVector& signatureOut,
    std::string& error) {
  ScopedAlg alg;
  NTSTATUS status = BCryptOpenAlgorithmProvider(alg.put(), BCRYPT_RSA_ALGORITHM, nullptr, 0);
  if (status < 0) {
    error = "BCryptOpenAlgorithmProvider(RSA) failed: " + NtStatusToString(status);
    return false;
  }

  ScopedKey privateKey;
  status = BCryptImportKeyPair(
      alg.get(),
      nullptr,
      BCRYPT_RSAFULLPRIVATE_BLOB,
      privateKey.put(),
      const_cast<PUCHAR>(privateKeyBlob.data()),
      static_cast<ULONG>(privateKeyBlob.size()),
      0);
  if (status < 0) {
    error = "BCryptImportKeyPair(private) failed: " + NtStatusToString(status);
    return false;
  }

  ByteVector hash;
  if (!Sha256(data, hash, error)) {
    return false;
  }

  BCRYPT_PSS_PADDING_INFO pssInfo{};
  pssInfo.pszAlgId = BCRYPT_SHA256_ALGORITHM;
  pssInfo.cbSalt = 32;

  ULONG sigSize = 0;
  status = BCryptSignHash(
      privateKey.get(),
      &pssInfo,
      hash.data(),
      static_cast<ULONG>(hash.size()),
      nullptr,
      0,
      &sigSize,
      BCRYPT_PAD_PSS);
  if (status < 0) {
    error = "BCryptSignHash size probe failed: " + NtStatusToString(status);
    return false;
  }

  signatureOut.assign(sigSize, 0);
  status = BCryptSignHash(
      privateKey.get(),
      &pssInfo,
      hash.data(),
      static_cast<ULONG>(hash.size()),
      signatureOut.data(),
      static_cast<ULONG>(signatureOut.size()),
      &sigSize,
      BCRYPT_PAD_PSS);
  if (status < 0) {
    error = "BCryptSignHash failed: " + NtStatusToString(status);
    return false;
  }

  signatureOut.resize(sigSize);
  return true;
}

bool VerifyRsaPssSha256(
    const ByteVector& publicKeyBlob,
    const ByteVector& data,
    const ByteVector& signature,
    std::string& error) {
  ScopedAlg alg;
  NTSTATUS status = BCryptOpenAlgorithmProvider(alg.put(), BCRYPT_RSA_ALGORITHM, nullptr, 0);
  if (status < 0) {
    error = "BCryptOpenAlgorithmProvider(RSA) failed: " + NtStatusToString(status);
    return false;
  }

  ScopedKey publicKey;
  status = BCryptImportKeyPair(
      alg.get(),
      nullptr,
      BCRYPT_RSAPUBLIC_BLOB,
      publicKey.put(),
      const_cast<PUCHAR>(publicKeyBlob.data()),
      static_cast<ULONG>(publicKeyBlob.size()),
      0);
  if (status < 0) {
    error = "BCryptImportKeyPair(public) failed: " + NtStatusToString(status);
    return false;
  }

  ByteVector hash;
  if (!Sha256(data, hash, error)) {
    return false;
  }

  BCRYPT_PSS_PADDING_INFO pssInfo{};
  pssInfo.pszAlgId = BCRYPT_SHA256_ALGORITHM;
  pssInfo.cbSalt = 32;

  status = BCryptVerifySignature(
      publicKey.get(),
      &pssInfo,
      hash.data(),
      static_cast<ULONG>(hash.size()),
      const_cast<PUCHAR>(signature.data()),
      static_cast<ULONG>(signature.size()),
      BCRYPT_PAD_PSS);

  if (status < 0) {
    error = "BCryptVerifySignature failed: " + NtStatusToString(status);
    return false;
  }

  return true;
}

void SecureWipe(ByteVector& buffer) {
  if (!buffer.empty()) {
    SecureZeroMemory(buffer.data(), buffer.size());
    buffer.clear();
  }
}

} // namespace ks::installer::crypto
