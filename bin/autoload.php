<?php

use pms\extend\microApp\command\MicroAppDescribeCommand;
use pms\extend\microApp\Setup;
use pms\hook\LifecycleHook;
use pms\hook\TerminalCommandHook;

if (class_exists('\pms\hook\LifecycleHook')) {
    LifecycleHook::mount(LIFECYCLE_BOOT, Setup::class);
}

if (class_exists('\pms\hook\TerminalCommandHook')) {
    TerminalCommandHook::mount(MicroAppDescribeCommand::class);
}
