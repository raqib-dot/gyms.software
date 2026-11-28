<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidFingerprintTemplate implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value)) {
            $fail('Invalid fingerprint data.');
            return;
        }

        $data = trim($value);

        if ($data === '') {
            $fail('Please place your finger on the scanner.');
            return;
        }

        // Comma-separated byte string (e.g. the kiosk service in simulation mode)
        if (str_contains($data, ',')) {
            $parts = explode(',', $data);

            // Hard bounds to avoid pathological payload sizes.
            $count = count($parts);
            if ($count < 100 || $count > 10000) {
                $fail('Invalid fingerprint data. Please try again.');
                return;
            }

            $uniqueValues = [];
            foreach ($parts as $part) {
                $part = trim($part);

                // Only allow unsigned integer bytes.
                if ($part === '' || !ctype_digit($part)) {
                    $fail('Invalid fingerprint data. Please try again.');
                    return;
                }

                $byte = (int) $part;
                if ($byte < 0 || $byte > 255) {
                    $fail('Invalid fingerprint data. Please try again.');
                    return;
                }

                $uniqueValues[$byte] = true;
            }

            // Reject trivially-constant payloads (common for bad captures / bogus inputs).
            if (count($uniqueValues) < 4) {
                $fail('Fingerprint capture looks invalid. Please try again.');
                return;
            }

            return;
        }

        // Otherwise assume base64-ish template (external biometric engine).
        if (strlen($data) < 100) {
            $fail('Invalid fingerprint data. Please try again.');
            return;
        }

        if (!preg_match('/^[A-Za-z0-9+\/_=-]+$/', $data)) {
            $fail('Invalid fingerprint data. Please try again.');
            return;
        }
    }
}
