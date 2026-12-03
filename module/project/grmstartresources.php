<?php
declare(strict_types=1);

/** Read the project receiver's private records and expose only displayable allocation fields. */
final class GrmStartResources
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';
    private const UNAVAILABLE = array('ready' => false, 'message' => '无法核验当前项目的 GRM 资源分配。');
    private const NO_KEY = array('ready' => false, 'message' => '尚无有效的 GRM 项目 Key。');

    public static function read(object $config, int $projectID, string $webRoot, bool $includeSettings = false): array
    {
        $instance = $config->grmKeyInstance ?? null;
        $root = $config->grmKeyPrivateRoot ?? null;
        $socket = $config->grmResourceSocket;
        $web = realpath($webRoot);
        if($projectID < 1 || !is_string($instance) || $instance === '' || !is_string($root) || !$web
            || !is_string($socket) || !str_starts_with($socket, '/') || str_contains($socket, "\0")
            || str_contains($root, "\0") || !self::privateDirectory($root)
            || $root === $web || str_starts_with($root, $web . '/')) return self::UNAVAILABLE;

        $deadline = hrtime(true) / 1e9 + 10;
        $dir = $root . '/' . $projectID;
        if(!is_executable($root)) return self::UNAVAILABLE;
        if(!file_exists($dir) && !is_link($dir)) return self::NO_KEY;
        if(!self::privateDirectory($dir) || !is_readable($dir) || !is_executable($dir)) return self::UNAVAILABLE;
        $paths = glob($dir . '/*.json', GLOB_NOSORT);
        if($paths === false) return self::UNAVAILABLE;
        if(!$paths) return self::NO_KEY;

        $deliveryTimes = array();
        foreach($paths as $path)
        {
            $modified = @filemtime($path);
            if($modified === false) return self::UNAVAILABLE;
            $deliveryTimes[$path] = $modified;
        }
        usort($paths, static fn($a, $b) => ($deliveryTimes[$b] <=> $deliveryTimes[$a]) ?: strcmp($a, $b));
        $newest = basename($paths[0]);
        // Store names only. A hint changes probe order, never the binding or GRM's authorization decision.
        $hintFile = $dir . '/.grm-read-order';
        $hint = !is_link($hintFile) && is_file($hintFile) ? @file_get_contents($hintFile, false, null, 0, 100) : false;
        $names = explode("\n", (string)$hint);
        if(count($names) === 2 && ($index = array_search($dir . '/' . $names[1], $paths, true)) !== false)
        {
            $paths = array_merge(array_slice($paths, $index), array_slice($paths, 0, $index));
            if($names[0] !== $newest)
            {
                $new = $dir . '/' . $newest;
                $paths = array_merge(array($new), array_diff($paths, array($new)));
            }
        }
        foreach($paths as $path)
        {
            if(hrtime(true) / 1e9 >= $deadline)
            {
                self::remember($hintFile, $hint, $newest, $path);
                return self::UNAVAILABLE;
            }
            $keyID = basename($path, '.json');
            if(!preg_match(self::UUID, $keyID) || is_link($path) || !is_file($path)
                || (fileperms($path) & 0077) !== 0) return self::UNAVAILABLE;
            $raw = @file_get_contents($path, false, null, 0, 8193);
            if($raw === false || strlen($raw) > 8192) return self::UNAVAILABLE;
            $key = json_decode($raw);
            if(($key->instance ?? null) !== $instance || !in_array($key->project_id ?? null, array($projectID, (string)$projectID), true)
                || ($key->key_id ?? null) !== $keyID || !is_string($key->grm_project_id ?? null)
                || !preg_match(self::UUID, $key->grm_project_id) || !is_string($key->token ?? null)
                || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $key->token)) return self::UNAVAILABLE;

            $reply = self::query($socket, $key->token, $deadline);
            if($reply === null || hrtime(true) / 1e9 >= $deadline)
            {
                self::remember($hintFile, $hint, $newest, $path);
                return self::UNAVAILABLE;
            }
            if(in_array($reply->status ?? null, array(401, 403), true)) continue; // Rotated or revoked.
            $body = $reply->body ?? null;
            if(($reply->status ?? null) !== 200 || ($body->instance ?? null) !== $instance
                || ($body->project_id ?? null) !== $projectID || ($body->grm_project_id ?? null) !== $key->grm_project_id)
                return self::UNAVAILABLE;
            $allocation = self::allocation($body, $includeSettings);
            if(isset($allocation['groups'])) self::remember($hintFile, $hint, $newest, $path);
            return $allocation;
        }
        return self::NO_KEY;
    }

    private static function remember(string $file, string|false $old, string $newest, string $path): void
    {
        $hint = $newest . "\n" . basename($path);
        if($old === $hint) return;
        $dir = dirname($file);
        if(!is_writable($dir)) return;
        $stage = @tempnam($dir, '.grm-order-');
        if($stage === false) return;
        try
        {
            if(dirname($stage) === $dir && @file_put_contents($stage, $hint) === strlen($hint)) @rename($stage, $file);
        }
        finally
        {
            if(file_exists($stage)) @unlink($stage);
        }
    }

    private static function privateDirectory(string $path): bool
    {
        return realpath($path) === $path && is_dir($path) && (fileperms($path) & 0077) === 0;
    }

    private static function query(string $path, string $token, float $deadline): ?object
    {
        clearstatcache(true);
        if(realpath($path) !== $path) return null;
        $dirs = array();
        for($dir = dirname($path); $dir !== '/'; $dir = dirname($dir)) $dirs[] = $dir;
        $dirs[] = '/';
        // Root-owned sticky directories (e.g. /tmp) protect each checked root-owned child from replacement.
        foreach(array_reverse($dirs) as $dir)
        {
            $stat = @lstat($dir);
            if(!$stat || $stat['uid'] !== 0 || ($stat['mode'] & 0170000) !== 0040000
                || (($stat['mode'] & 0022) && !($stat['mode'] & 01000))) return null;
        }
        $stat = @lstat($path);
        if(!$stat || $stat['uid'] !== 0 || ($stat['mode'] & 0170000) !== 0140000) return null;
        $remaining = $deadline - hrtime(true) / 1e9;
        if($remaining <= 0) return null;
        $stream = @stream_socket_client('unix://' . $path, $errno, $error, $remaining);
        if(!$stream) return null;
        try
        {
            if(!stream_set_blocking($stream, false) || @fwrite($stream, $token . "\n") !== 44) return null;
            $line = '';
            do
            {
                $micros = (int)(($deadline - hrtime(true) / 1e9) * 1000000);
                $read = array($stream);
                $write = $except = null;
                if($micros <= 0 || @stream_select($read, $write, $except, intdiv($micros, 1000000), $micros % 1000000) !== 1) return null;
                $chunk = @fread($stream, 8192);
                if($chunk === false || $chunk === '') return null;
                $line .= $chunk;
                if(strlen($line) > 2 * 1024 * 1024 + 127) return null;
            } while(!str_contains($chunk, "\n"));
            if(!str_ends_with($line, "\n")) return null;
            $reply = json_decode($line, false, 16);
            return is_object($reply) ? $reply : null;
        }
        finally
        {
            fclose($stream);
        }
    }

    private static function allocation(object $body, bool $includeSettings): array
    {
        if(!is_bool($body->ready ?? null) || !is_string($body->revision ?? null)
            || !preg_match('/^[0-9a-f]{64}$/D', $body->revision) || !is_object($body->settings ?? null)
            || !is_string($body->github_repository ?? null)) return self::UNAVAILABLE;
        $repo = $body->github_repository;
        if($repo !== '' && !preg_match('~^https://github\.com/[a-z0-9-]+/[a-z0-9_.-]+/?$~iD', $repo)) return self::UNAVAILABLE;
        $groups = array();
        $settings = array();
        foreach(array('models', 'servers', 'tools', 'repositories') as $group)
        {
            $items = $body->settings->$group ?? null;
            if(!is_array($items)) return self::UNAVAILABLE;
            $groups[$group] = array();
            if($includeSettings) $settings[$group] = array();
            foreach($items as $item)
            {
                if(!is_string($item->id ?? null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $item->id)
                    || !is_string($item->revision ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $item->revision)) return self::UNAVAILABLE;
                $groups[$group][] = $item->id;
                if($includeSettings) $settings[$group][] = array('id' => $item->id, 'revision' => $item->revision);
            }
        }
        $target = $body->controller ?? null;
        $controller = null;
        if($target !== null)
        {
            $node = $target->node_id ?? null;
            $root = $target->project_root ?? null;
            if(!is_object($target) || !is_string($node) || !in_array($node, $groups['servers'], true)
                || !is_string($root) || trim($root) !== $root || preg_match('/[\x00-\x1f\x7f]/', $root)
                || !preg_match('~^(?:/|[A-Za-z]:[/\\\\]|\\\\\\\\[^\\\\/]+[\\\\/][^\\\\/]+)~D', $root)) return self::UNAVAILABLE;
            $controller = array('node_id' => $node, 'project_root' => $root);
        }
        if($body->ready && $controller === null) return self::UNAVAILABLE;
        $result = array('controller' => $controller, 'ready' => $body->ready, 'message' => $body->ready ? 'GRM 资源已就绪。' : 'GRM 资源分配中。',
            'project' => $body->grm_project_id, 'revision' => $body->revision, 'repository' => $repo, 'groups' => $groups);
        if($includeSettings && $body->ready) $result['settings'] = $settings;
        return $result;
    }
}
