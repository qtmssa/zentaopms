<?php
declare(strict_types=1);

final class ProjectInitializationBridge
{
    public static function run(array $config, string $action, int $projectID, string $account, ?string $previous = null): array
    {
        $identity = json_encode(array(
            'instance' => $config['instance'],
            'project_id' => $projectID,
            'principal' => $account,
            'previous_request_id' => $previous,
        ), JSON_THROW_ON_ERROR);
        $pipes = array();
        $command = array($config['python'], '-B', '-m', 'extensions.epic.scripts.zentao_initialization_workbench',
            '--factory', $config['factory'], $action);
        $process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'),
            2 => array('file', $config['errorLog'], 'a')), $pipes, $config['root'], null, array('bypass_shell' => true));
        if(!is_resource($process)) return array('status' => 'unavailable');

        fwrite($pipes[0], $identity);
        fclose($pipes[0]);
        $raw = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if($exitCode !== 0 || !is_array($result) || !isset($result['status'])) return array('status' => 'unavailable');
        return $result;
    }

    public static function label(array $result): string
    {
        $state = $result['receipt']['status'] ?? $result['status'];
        return match($state)
        {
            'created' => '已创建',
            'allocating_resources' => '资源分配中',
            'initializing' => '初始化中',
            'waiting_input' => '等待补充',
            'blocked' => '初始化受阻',
            'ready' => '就绪',
            'accepted' => '初始化已受理',
            'published', 'pending' => '已发起，等待初始化回执',
            'delivery_pending' => '已发布，等待初始化方接收',
            'settings_conflict' => '设置版本与首次发布冲突',
            'settings_unavailable', 'settings_changed' => '项目设置待核对',
            'allocation_unavailable' => '无法核验项目资源分配',
            'authorization_revoked' => '初始化权限已撤销',
            'project_unavailable' => '无法读取禅道项目和团队',
            'publication_failed' => '项目快照发布失败',
            'receipt_unavailable' => '初始化回执暂不可读',
            default => '项目初始化服务暂不可用',
        };
    }
}
