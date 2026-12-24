<?php

namespace pms\extend\microApp;

use pms\facade\Ctx;
use pms\facade\Path;

/**
 * 平台配置读取：首次读取时按服务声明 manage.cfg_db 登记的全部配置键向 server 批量取回，同一请求上下文内复用。
 */
final class MicroAppPlatformConfig
{
    private const CTX_KEY = 'micro_app_platform_config';

    /** 读取单个平台配置，未设置时为 null。 */
    public static function get(string $key): mixed
    {
        $all = Ctx::has(self::CTX_KEY) ? Ctx::get(self::CTX_KEY) : null;
        if (!is_array($all)) {
            $all = MicroAppServer::call('/base/PlatformConfigGet', ['keys' => self::declaredKeys()]);
            Ctx::set(self::CTX_KEY, $all);
        }
        return $all[$key] ?? null;
    }

    /** 保存单个平台配置，键须在服务声明 manage.cfg_db 中登记。 */
    public static function save(string $key, mixed $value): bool
    {
        Ctx::set(self::CTX_KEY, null);
        return MicroAppServer::call('/base/PlatformConfigSave', ['key' => $key, 'value' => $value]);
    }

    /** @return list<string> 服务声明 manage.cfg_db 登记的配置键 */
    private static function declaredKeys(): array
    {
        $file = MicroAppContext::manifest()['manage']['cfg_db'];
        $data = json_decode((string)file_get_contents(Path::getRoot(ltrim($file, '/'))), true, 512, JSON_THROW_ON_ERROR);
        return array_values(array_column($data['data'], 'key'));
    }
}
