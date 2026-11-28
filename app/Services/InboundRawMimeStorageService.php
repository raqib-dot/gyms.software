<?php

namespace App\Services;

use App\Models\ReachConversationIngressEvent;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class InboundRawMimeStorageService
{
    public function fetchRawMime(ReachConversationIngressEvent $event): string
    {
        return $this->fetchRawMimeLocation(
            (string) $event->bucket,
            (string) $event->object_key,
        );
    }

    public function deleteRawMime(ReachConversationIngressEvent $event): void
    {
        $this->deleteRawMimeLocation(
            (string) $event->bucket,
            (string) $event->object_key,
        );
    }

    /**
     * @return array{bucket:string,object_key:string}
     */
    public function storeMailcowRawMime(string $rawMime): array
    {
        $basePath = trim((string) Setting::get('mail.mailcow.inbound.storage_path', 'mailcow-inbound'), '/');
        $basePath = $basePath !== '' ? $basePath : 'mailcow-inbound';
        $path = $basePath.'/'.now()->format('Y/m/d').'/'.(string) Str::uuid().'.eml';

        Storage::disk('local')->put($path, $rawMime);

        return [
            'bucket' => 'local-mailcow',
            'object_key' => $path,
        ];
    }

    public function fetchRawMimeLocation(string $bucket, string $key): string
    {
        if ($bucket === 'local-mailcow') {
            return Storage::disk('local')->get($key);
        }

        throw new RuntimeException(sprintf('Unsupported inbound mail storage bucket [%s].', $bucket));
    }

    public function deleteRawMimeLocation(string $bucket, string $key): void
    {
        if ($bucket === 'local-mailcow') {
            Storage::disk('local')->delete($key);

            return;
        }

        throw new RuntimeException(sprintf('Unsupported inbound mail storage bucket [%s].', $bucket));
    }
}
