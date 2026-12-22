<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Writes an audit_logs row whenever the model is created, updated, deleted or
 * restored. Hidden attributes (passwords, tokens) and timestamps are never logged.
 */
trait RecordsAudit
{
    public static function bootRecordsAudit(): void
    {
        static::created(function (Model $model) {
            AuditLog::record('created', $model, null, $model->auditable($model->getAttributes()));
        });

        static::updated(function (Model $model) {
            $changes = $model->auditable($model->getChanges());

            if ($changes === []) {
                return;
            }

            $old = [];
            foreach (array_keys($changes) as $key) {
                $old[$key] = $model->getRawOriginal($key);
            }

            AuditLog::record('updated', $model, $old, $changes);
        });

        static::deleted(function (Model $model) {
            $action = method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting() ? 'soft_deleted' : 'deleted';
            AuditLog::record($action, $model, $model->auditable($model->getAttributes()), null);
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(fn (Model $model) => AuditLog::record('restored', $model));
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function auditable(array $attributes): array
    {
        return Arr::except($attributes, [...$this->getHidden(), 'created_at', 'updated_at', 'deleted_at']);
    }
}
