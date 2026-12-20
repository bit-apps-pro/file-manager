<?php

namespace BitApps\FM\Drive\Service;

\defined('ABSPATH') || exit();

/**
 * One setting a drive service asks for on the Drives screen; a secret field's value never goes back to the browser.
 */
final class ServiceField
{
    public const TEXT = 'text';

    public const URL = 'url';

    public const SELECT = 'select';

    public const SWITCH = 'switch';

    public const SECRET = 'secret';

    private string $name;

    private string $label;

    private string $type;

    private bool $required;

    private array $options;

    private string $help;

    /**
     * Keeps the field's name, label, type, whether it is required, its select options and its help text.
     *
     * @param array<string, string> $options value => label, for a select field
     */
    public function __construct(string $name, string $label, string $type, bool $required = false, array $options = [], string $help = '')
    {
        $this->name     = $name;
        $this->label    = $label;
        $this->type     = $type;
        $this->required = $required;
        $this->options  = $options;
        $this->help     = $help;
    }

    /**
     * Returns the field's name, the key of its value in the settings or the secrets.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Tells whether the value is a secret.
     */
    public function secret(): bool
    {
        return $this->type === self::SECRET;
    }

    /**
     * Returns the field as the Drives screen gets it.
     */
    public function toArray(): array
    {
        return [
            'name'     => $this->name,
            'label'    => $this->label,
            'type'     => $this->type,
            'required' => $this->required,
            'secret'   => $this->secret(),
            'options'  => $this->options,
            'help'     => $this->help,
        ];
    }
}
