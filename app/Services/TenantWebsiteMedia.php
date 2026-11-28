<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A gym's public website files: library uploads, hero images, the social
 * image, favicons and their web manifest. They sit on the public disk under
 * website/<gym id>/ and are served from /storage/website/<gym id>/. The folder
 * is named after the gym's id on its node, and the id changes in a move, so a
 * move puts the files in the gym's own folder on the target and points the
 * website settings there.
 *
 * The settings name these files three ways: a disk path
 * (website/1/library/a.png), a /storage URL (/storage/website/1/branding/x,
 * the favicons' folder) or a full URL on the old node's host
 * (https://node.gyms.software/storage/website/1/library/a.png, which is what
 * the library saves). After the move each one names the target's folder, and
 * a full URL becomes a /storage URL: the old node's host may be gone, and
 * whichever host serves the gym serves its /storage files.
 */
final class TenantWebsiteMedia
{
    public const DISK = 'public';

    /** Files whose text names other website files, such as a web manifest's icons. */
    private const TEXT_EXTENSIONS = ['json', 'webmanifest'];

    // A /storage URL, alone or inside a longer string such as a custom
    // section's HTML, with or without a host in front.
    private const URL_PATTERN = '~(?:(?:https?:)?//[^/\s"\'<>]+)?/storage/website/(\d+)(?=[/\s"\'<>?#]|$)((?:/[^\s"\'<>?#]*)?)~i';

    public static function directory(int $gymId): string
    {
        return 'website/'.$gymId;
    }

    /**
     * Every file in the gym's website folder on this node, in a fixed order.
     *
     * @return list<string>
     */
    public function files(int $gymId): array
    {
        $disk = Storage::disk(self::DISK);
        $directory = self::directory($gymId);
        if (! $disk->exists($directory)) {
            return [];
        }

        $files = $disk->allFiles($directory);
        sort($files, SORT_STRING);

        return array_values($files);
    }

    /**
     * The gym id and the path inside its folder for a file in a website
     * folder, or null for any other path.
     *
     * @return array{gym_id: int, rest: string}|null
     */
    public function parsePath(string $path): ?array
    {
        if (! preg_match('#^website/(\d+)/(.+)$#', $path, $matches)) {
            return null;
        }

        return ['gym_id' => (int) $matches[1], 'rest' => $matches[2]];
    }

    /**
     * Where a file from the gym's website folder on another node goes here.
     */
    public function targetPath(string $sourcePath, int $targetGymId): ?string
    {
        $parsed = $this->parsePath($sourcePath);

        return $parsed !== null ? self::directory($targetGymId).'/'.$parsed['rest'] : null;
    }

    /**
     * A text file that names other files in the folder (the web manifest names
     * the favicons) names them in the target's folder. Anything else, and text
     * that is not JSON, is saved as it came.
     */
    public function rewriteContents(string $path, string $bytes, int $sourceGymId, int $targetGymId): string
    {
        if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TEXT_EXTENSIONS, true)) {
            return $bytes;
        }

        $decoded = json_decode($bytes, true);
        if (! is_array($decoded)) {
            return $bytes;
        }

        $changed = [];
        $rewritten = $this->rewriteTree(
            $decoded,
            fn (int $gymId, string $rest): ?array => $gymId === $sourceGymId ? [$targetGymId, $rest] : null,
            '',
            $changed,
        );

        if ($changed === []) {
            return $bytes;
        }

        return json_encode($rewritten, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    /**
     * The gym's settings with every website reference to the file pointed at
     * its copy here: references to the file itself, and to a folder it is in
     * (the favicons are named by their folder). A reference to any other file
     * is left alone, so a file that never arrived keeps the address it had.
     *
     * @param  array<string, mixed>  $settings
     * @return array{settings: array<string, mixed>, changed: list<string>}
     */
    public function rewriteSettings(array $settings, string $sourcePath, string $destination): array
    {
        $source = $this->parsePath($sourcePath);
        $target = $this->parsePath($destination);
        if ($source === null || $target === null || ! is_array($settings['website'] ?? null)) {
            return ['settings' => $settings, 'changed' => []];
        }

        $changed = [];
        $settings['website'] = $this->rewriteTree(
            $settings['website'],
            function (int $gymId, string $rest) use ($source, $target): ?array {
                if ($gymId !== $source['gym_id']) {
                    return null;
                }

                if ($rest === $source['rest']) {
                    return [$target['gym_id'], $target['rest']];
                }

                if ($rest === '' || str_starts_with($source['rest'], $rest.'/')) {
                    return [$target['gym_id'], $rest];
                }

                return null;
            },
            'website',
            $changed,
        );

        return ['settings' => $settings, 'changed' => $changed];
    }

    /**
     * Rewrite the gym's settings on this node for a file now in place here
     * (see rewriteSettings). Written straight to the table, like the other
     * copied files, so it does not start the gym's save side effects.
     *
     * @return list<string> the settings that changed, as dot paths
     */
    public function pointSettingsAt(int $gymId, string $sourcePath, string $destination): array
    {
        return DB::transaction(function () use ($gymId, $sourcePath, $destination): array {
            $raw = DB::table('gyms')->where('id', $gymId)->lockForUpdate()->value('settings');
            $settings = is_string($raw) ? json_decode($raw, true) : $raw;
            if (! is_array($settings)) {
                return [];
            }

            $result = $this->rewriteSettings($settings, $sourcePath, $destination);
            if ($result['changed'] !== []) {
                DB::table('gyms')->where('id', $gymId)->update(['settings' => json_encode($result['settings'])]);
            }

            return $result['changed'];
        });
    }

    /**
     * @param  array<mixed>  $tree
     * @param  \Closure(int, string): (array{0: int, 1: string}|null)  $map  the new gym id and path for a reference, or null to keep it
     * @param  list<string>  $changed
     * @return array<mixed>
     */
    private function rewriteTree(array $tree, \Closure $map, string $prefix, array &$changed): array
    {
        foreach ($tree as $key => $value) {
            $keyPath = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $tree[$key] = $this->rewriteTree($value, $map, $keyPath, $changed);
            } elseif (is_string($value)) {
                $rewritten = $this->rewriteString($value, $map);
                if ($rewritten !== $value) {
                    $tree[$key] = $rewritten;
                    $changed[] = $keyPath;
                }
            }
        }

        return $tree;
    }

    /**
     * @param  \Closure(int, string): (array{0: int, 1: string}|null)  $map
     */
    private function rewriteString(string $value, \Closure $map): string
    {
        // A disk path is the whole value, never part of a sentence.
        if (preg_match('#^website/(\d+)(/.*)?$#', $value, $matches)) {
            [$rest, $slash] = $this->splitRest($matches[2] ?? '');
            $mapped = $map((int) $matches[1], $rest);

            return $mapped !== null ? $this->build('website/', $mapped, $slash) : $value;
        }

        // Without the leading slash, as asset() takes it.
        if (preg_match('#^storage/website/(\d+)(/[^?\#]*)?([?\#].*)?$#', $value, $matches)) {
            [$rest, $slash] = $this->splitRest($matches[2] ?? '');
            $mapped = $map((int) $matches[1], $rest);

            return $mapped !== null ? $this->build('storage/website/', $mapped, $slash).($matches[3] ?? '') : $value;
        }

        return (string) preg_replace_callback(self::URL_PATTERN, function (array $matches) use ($map): string {
            [$rest, $slash] = $this->splitRest($matches[2]);
            $mapped = $map((int) $matches[1], $rest);

            return $mapped !== null ? $this->build('/storage/website/', $mapped, $slash) : $matches[0];
        }, $value);
    }

    /**
     * @return array{0: string, 1: string} the path inside the gym's folder, and the trailing slash if it had one
     */
    private function splitRest(string $rest): array
    {
        return [trim($rest, '/'), str_ends_with($rest, '/') ? '/' : ''];
    }

    /**
     * @param  array{0: int, 1: string}  $mapped
     */
    private function build(string $prefix, array $mapped, string $slash): string
    {
        [$gymId, $rest] = $mapped;

        return $prefix.$gymId.($rest !== '' ? '/'.$rest : '').$slash;
    }
}
