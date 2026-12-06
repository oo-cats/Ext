<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

use Flarum\Foundation\AbstractServiceProvider;
use Local\Ext\Lua\Business\MysqlRules;

final class Services extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(MysqlRules::class);
    }
}
