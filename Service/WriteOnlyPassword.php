<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Typecho\Widget\Helper\Form\Element;
use Typecho\Widget\Helper\Form\Element\Password;
use Typecho\Widget\Helper\Layout;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Write-only password form input that never echoes stored secrets back into HTML
 * across Typecho 1.2.1, 1.3.0, and 1.3.1-rc (master).
 */
final class WriteOnlyPassword extends Password
{
    /**
     * @param array<mixed>|null $options
     */
    public function input(?string $name = null, ?array $options = null): ?Layout
    {
        $input = parent::input($name, $options);
        if ($input !== null) {
            $input->setAttribute('value', '');
            $input->setAttribute('autocomplete', 'new-password');
        }

        return $input;
    }

    /**
     * @param mixed $value
     */
    public function value($value): Element
    {
        $this->value = '';
        $this->inputValue('');

        return $this;
    }

    /**
     * @param mixed $value
     */
    protected function inputValue($value): void
    {
        if ($this->input !== null) {
            $this->input->setAttribute('value', '');
            $this->input->setAttribute('autocomplete', 'new-password');
        }
    }
}
