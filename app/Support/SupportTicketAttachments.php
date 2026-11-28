<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Which files people may attach to support tickets and member support cases.
 *
 * Attachments are stored on the public disk and served from the app origin,
 * so a file saved as .html, .svg, .xml or .js would run script for the staff
 * who open it. Only types a browser shows without running script are allowed.
 */
final class SupportTicketAttachments
{
    public const EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp',
        'pdf', 'txt', 'csv',
        'doc', 'docx', 'xls', 'xlsx',
    ];

    public const MAX_KILOBYTES = 10240;

    /**
     * Word and Excel files are zip or compound-document containers inside.
     * Some real ones (Google Docs and LibreOffice exports) are detected only
     * as that container, so for these names a container is accepted too.
     */
    private const OFFICE_EXTENSIONS = ['doc', 'docx', 'xls', 'xlsx'];

    private const OFFICE_CONTAINERS = ['zip', 'bin', 'cdf', 'msi', 'ole', ''];

    public const INVALID_MESSAGE = 'Attach a picture, PDF, text or CSV file, or a Word or Excel document.';

    /**
     * Validation rules for one attachment (use for "attachments.*").
     * "extensions" checks the name the file was uploaded with, and the
     * closure checks what its contents really are, so HTML renamed to .txt
     * fails.
     *
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        $allowed = implode(',', self::EXTENSIONS);

        return [
            'file',
            'max:' . self::MAX_KILOBYTES,
            'extensions:' . $allowed,
            static function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value instanceof UploadedFile && self::contentIsAllowed($value)) {
                    return;
                }

                $fail(self::INVALID_MESSAGE);
            },
        ];
    }

    private static function contentIsAllowed(UploadedFile $file): bool
    {
        $guessed = strtolower((string) $file->guessExtension());

        if (in_array($guessed, self::EXTENSIONS, true)) {
            return true;
        }

        return in_array(strtolower($file->getClientOriginalExtension()), self::OFFICE_EXTENSIONS, true)
            && in_array($guessed, self::OFFICE_CONTAINERS, true);
    }

    /**
     * The extension to save an attachment under, always one from the
     * allow-list, or null when the file is not an allowed type at all. What
     * the contents are comes first, so a picture named report.pdf is saved
     * as a picture; the uploaded name decides only for Word and Excel files
     * detected as their container.
     */
    public static function storedExtension(UploadedFile $file): ?string
    {
        $candidates = [
            (string) $file->guessExtension(),
            $file->getClientOriginalExtension(),
        ];

        foreach ($candidates as $candidate) {
            $extension = strtolower($candidate);

            if (in_array($extension, self::EXTENSIONS, true)) {
                return $extension;
            }
        }

        return null;
    }
}
