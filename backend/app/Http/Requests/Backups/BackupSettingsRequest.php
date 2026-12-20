<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * A request to save the backup settings: part size and skip patterns.
 */
class BackupSettingsRequest extends BackupRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'partSizeMb'   => ['required', 'integer'],
            'skipPatterns' => ['nullable', 'array'],
        ];
    }
}
