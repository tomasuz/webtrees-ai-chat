<?php

/**
 * webtrees AI chat: ask questions about a family tree using a local
 * language model with an OpenAI-compatible API (e.g. Strata).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace Tomasuz\WebtreesAiChat;

use Fisharebest\Webtrees\Registry;

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';

    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($file)) {
            require $file;
        }
    }
});

return Registry::container()->get(AiChatModule::class);
