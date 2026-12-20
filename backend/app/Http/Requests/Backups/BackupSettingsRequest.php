<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * A request to save the backup settings: part size, skip patterns, encryption and a passphrase change.
 */
class BackupSettingsRequest extends BackupRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'partSizeMb'       => ['required', 'integer'],
            'skipPatterns'     => ['nullable', 'array'],
            'encrypt'          => ['nullable', 'boolean'],
            'passphrase'       => ['nullable', 'string', 'max:4096'],
            'removePassphrase' => ['nullable', 'boolean'],
        ];
    }
}
