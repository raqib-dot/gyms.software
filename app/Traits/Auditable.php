<?php

namespace App\Traits;

use App\Models\AuditLog;

trait Auditable
{
    /**
     * Store original values for audit (outside model attributes).
     */
    protected static array $auditOriginalValuesStorage = [];

    /**
     * Boot the auditable trait.
     */
    public static function bootAuditable(): void
    {
        static::created(function ($model) {
            if (static::shouldAudit()) {
                AuditLog::logCreated($model);
            }
        });

        static::updating(function ($model) {
            if (static::shouldAudit()) {
                // Store original values in static storage keyed by model ID
                $key = get_class($model) . ':' . $model->getKey();
                static::$auditOriginalValuesStorage[$key] = $model->getOriginal();
            }
        });

        static::updated(function ($model) {
            $key = get_class($model) . ':' . $model->getKey();
            if (static::shouldAudit() && isset(static::$auditOriginalValuesStorage[$key])) {
                AuditLog::logUpdated($model, static::$auditOriginalValuesStorage[$key]);
                unset(static::$auditOriginalValuesStorage[$key]);
            }
        });

        static::deleted(function ($model) {
            if (static::shouldAudit()) {
                AuditLog::logDeleted($model);
            }
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(function ($model) {
                if (static::shouldAudit()) {
                    AuditLog::log($model, AuditLog::EVENT_RESTORED);
                }
            });
        }
    }

    /**
     * Determine if auditing should be enabled.
     */
    protected static function shouldAudit(): bool
    {
        // Skip during seeding or if explicitly disabled
        if (app()->runningInConsole() && !app()->runningUnitTests()) {
            return config('audit.log_in_console', false);
        }

        return config('audit.enabled', true);
    }

    /**
     * Get the attributes that should be excluded from auditing.
     */
    public function getAuditExclude(): array
    {
        return property_exists($this, 'auditExclude') ? $this->auditExclude : [
            'password',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
            'pin_code',
            'biometric_template',
        ];
    }

    /**
     * Get the audit logs for this model.
     */
    public function auditLogs()
    {
        return $this->morphMany(AuditLog::class, 'auditable');
    }

    /**
     * Log a custom audit event for this model.
     */
    public function logAuditEvent(string $event, ?array $data = null, ?string $notes = null): AuditLog
    {
        return AuditLog::logCustomEvent($event, $this, null, $data, $notes);
    }
}