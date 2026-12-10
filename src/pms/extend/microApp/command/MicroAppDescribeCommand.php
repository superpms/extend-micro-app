<?php

namespace pms\extend\microApp\command;

use pms\app\TerminalCommandApp;
use pms\extend\microApp\MicroAppInterfaces;
use pms\helper\microApp\MicroAppException;

/** 从接口类声明导出接口描述，指定 output 时写入文件。 */
class MicroAppDescribeCommand extends TerminalCommandApp
{
    protected string $name = 'micro-app:describe';
    protected string $description = '导出微服务接口描述';
    protected array $validate = [
        'output' => [
            'type' => COMMAND_OPTION_TYPE,
            'des' => '输出文件，留空时输出到终端',
            'default' => '',
        ],
    ];

    public function entry(): void
    {
        $content = json_encode(MicroAppInterfaces::describe(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $file = (string)$this->input->getOption('output');
        if ($file === '') {
            $this->output->writeLn($content);
            return;
        }
        if (file_put_contents($file, $content . PHP_EOL) === false) {
            throw new MicroAppException('接口描述写入失败：' . $file);
        }
        $this->output->writeLn('接口描述已写入 ' . $file);
    }
}
