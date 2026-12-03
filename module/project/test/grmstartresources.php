<?php
declare(strict_types=1);

/* Isolated CLI regression. The peer uses a real Unix socket. The project model records native starts in memory. */
if(PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/grmstartresources.php';

if(($argv[1] ?? '') === '--peer')
{
    $listener = stream_socket_server('unix://' . $argv[3]);
    if(!$listener || !chgrp($argv[3], (int)$argv[4]) || !chmod($argv[3], 0660)) exit(1);
    // Match the installed relay: create a root-owned socket, then handle only synthetic requests as the fixture user.
    if(!posix_setgid((int)$argv[4]) || !posix_setuid((int)$argv[5])) exit(1);
    echo "ready\n";
    while($client = stream_socket_accept($listener, -1))
    {
        $wire = fgets($client, 46);
        $fixture = json_decode(file_get_contents($argv[2] . '/peer.json'));
        $active = $wire === $fixture->token . "\n";
        file_put_contents($argv[2] . '/queries', $active ? 'A' : 'R', FILE_APPEND);
        if(!$active && !empty($fixture->rejectDelay)) usleep($fixture->rejectDelay);
        $line = $active ? $fixture->line : "{\"status\":403,\"body\":null}\n";
        @fwrite($client, $line);
        fclose($client);
    }
    exit;
}

#[AllowDynamicProperties]
class control
{
    public function sendError($message) { return array('error' => $message); }
    public function sendSuccess($data)  { return 'started'; }
    public function send($data)         { return $data; }
    public function display(...$args)   { return 'form'; }
}
class common
{
    public static bool $allowed = true;
    public static function hasPriv($module, $action) { return self::$allowed; }
}
class projectModel
{
    public int $starts = 0;
    public bool $visible = true;
    public object $row;
    public function getByID($id) { return $this->row; }
    public function checkPriv($id) { return $this->visible; }
    public static function isClickable($project, $action) { return $project->status === 'wait'; }
    public function start($id, $data) { ++$this->starts; return array(); }
}
class form
{
    public static function data($schema, $id) { return (object)array(); }
}
class dao
{
    public static function isError() { return false; }
}
require_once dirname(__DIR__) . '/control.php';

function check(bool $ok, string $case): void
{
    if(!$ok) throw new RuntimeException($case);
    echo "PASS $case\n";
}

$parent = getenv('GRM_TEST_TMPDIR') ?: sys_get_temp_dir();
if(posix_geteuid() !== 0) throw new RuntimeException('Run the fixture launcher as root to create the trusted socket. The client runs unprivileged.');
$user = posix_getpwnam('es_web') ?: posix_getpwnam('nobody');
$root = $parent . '/grm-start-' . bin2hex(random_bytes(6));
if(!mkdir($root, 0700)) throw new RuntimeException('private fixture directory');
umask(0077);
$relay = $root . '-relay';
if(!mkdir($relay, 0711) || !mkdir("$relay/endpoint", 0711) || !chmod($relay, 0711) || !chmod("$relay/endpoint", 0711)
    || !chown($root, $user['uid'])) throw new RuntimeException('fixture ownership');
$config = (object)array('grmKeyPrivateRoot' => $root, 'grmKeyInstance' => 'fixture', 'grmResourceSocket' => "$relay/endpoint/resource.sock",
    'project' => (object)array('form' => (object)array('start' => array())));
$web = __DIR__;
$keyID = '00000000-0000-4000-8000-000000000001';
$grmID = '00000000-0000-4000-8000-000000000002';
$token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$key = array('instance' => 'fixture', 'project_id' => '31', 'grm_project_id' => $grmID, 'key_id' => $keyID, 'token' => $token);
$keyPath = "$root/31/$keyID.json";
$revision = hash('sha256', 'sample allocation');
$settings = array();
foreach(array('models' => 'model-1', 'servers' => 'server-1', 'tools' => 'grm-policy', 'repositories' => 'entry') as $group => $id)
    $settings[$group] = array(array('id' => $id, 'revision' => $revision));
$body = array('instance' => 'fixture', 'project_id' => 31, 'grm_project_id' => $grmID, 'revision' => $revision,
    'controller' => array('node_id' => 'server-1', 'project_root' => '/srv/fixture'),
    'ready' => true, 'github_repository' => 'https://github.com/example/project', 'settings' => $settings);
$rejectDelay = 0;
$writeLine = function(string $line) use ($root, $token, &$rejectDelay)
{
    file_put_contents("$root/peer.json", json_encode(array('token' => $token, 'line' => $line, 'rejectDelay' => $rejectDelay)));
};
$reply = function($body, int $status = 200) use ($writeLine)
{
    $writeLine(json_encode(array('status' => $status, 'body' => $body)) . "\n");
};
$read = fn() => GrmStartResources::read($config, 31, $web);
$controller = (new ReflectionClass(project::class))->newInstanceWithoutConstructor();
$controller->view = new stdClass();
$controller->config = $config;
$controller->app = (object)array('wwwRoot' => $web, 'user' => (object)array('account' => 'fixture-user'));
$controller->lang = (object)array('project' => (object)array('accessDenied' => 'denied'));
$controller->post = (object)array('comment' => '', 'confirmNewSettings' => null);
$controller->project = new projectModel();
$controller->project->row = (object)array('id' => 31, 'type' => 'project', 'deleted' => false, 'status' => 'wait');
$controller->projectZen = new class {
    public function prepareStartExtras($data) { return $data; }
    public function responseAfterStart(...$args) {}
    public function buildStartForm($project) {}
};
$socket = $config->grmResourceSocket;
$other = '00000000-0000-4000-8000-000000000003';
$peer = null;
try
{
    $peer = proc_open(array(PHP_BINARY, __FILE__, '--peer', $root, $socket, $user['gid'], $user['uid']), array(1 => array('pipe', 'w')), $pipes);
    if(!$peer || fgets($pipes[1]) !== "ready\n") throw new RuntimeException('socket fixture');
    fclose($pipes[1]);
    if(!posix_initgroups($user['name'], $user['gid']) || !posix_setegid($user['gid']) || !posix_seteuid($user['uid']))
        throw new RuntimeException('fixture client identity');
    $_POST = array('ready' => true, 'settings' => $settings);
    $missing = $read();
    check(isset($controller->start(31)['error']) && $controller->project->starts === 0, 'missing key blocks native POST');
    mkdir("$root/31", 0700);
    file_put_contents($keyPath, json_encode($key));
    $reply($body);
    $_POST = array();
    $controller->start(31);
    $shown = $controller->view->grmResources;
    check($shown['ready'] && $shown['groups'] === array_map(fn($items) => array_column($items, 'id'), $settings)
        && $shown['repository'] === $body['github_repository'] && !str_contains(json_encode($shown), $token), 'GET projects all four resource groups without the credential');
    check($shown['controller'] === $body['controller'], 'controller and project directory reach the native form');
    $_POST = array('controller' => $body['controller'], 'ready' => true);
    foreach(array(null, array('node_id' => 'other', 'project_root' => '/srv/fixture'),
        array('node_id' => 'server-1', 'project_root' => 'relative'),
        array('node_id' => 'server-1', 'project_root' => "/site\0/control")) as $invalid)
    {
        $reply(array_replace($body, array('controller' => $invalid)));
        check(isset($controller->start(31)['error']) && $controller->project->starts === 0, 'invalid or missing live controller blocks native start');
    }
    foreach(array('D:\\project', '\\\\host\\share\\project') as $valid)
    {
        $reply(array_replace($body, array('controller' => array('node_id' => 'server-1', 'project_root' => $valid))));
        check($read()['controller']['project_root'] === $valid, 'preserves absolute Windows target');
    }
    $reply($body);
    // Change only fixture ownership/modes; every read runs with the normal web UID.
    $queries = fn() => file_get_contents("$root/queries");
    $before = $queries();
    foreach(array(array($socket, $user['uid'], 0660), array("$relay/endpoint", $user['uid'], 0711),
        array($relay, $user['uid'], 01777), array($relay, 0, 0777)) as [$entry, $owner, $mode])
    {
        if(!posix_seteuid(0) || !chown($entry, $owner) || !chmod($entry, $mode) || !posix_seteuid($user['uid']))
            throw new RuntimeException('fixture rejected-path setup');
        $denied = $read();
        check(!$denied['ready'] && $queries() === $before, "untrusted " . basename($entry) . " uid=$owner mode=" . decoct($mode) . " receives zero requests");
        if(!posix_seteuid(0) || !chown($entry, 0) || !chmod($entry, $entry === $socket ? 0660 : 0711)
            || !posix_seteuid($user['uid'])) throw new RuntimeException('fixture trusted-path restoration');
    }
    check($read()['ready'], 'restored root-owned chain under sticky /tmp accepts unprivileged client');
    $_POST = array('ready' => true, 'settings' => $settings);
    $reply(array_replace($body, array('ready' => false)));
    check(isset($controller->start(31)['error']) && $controller->project->starts === 0, 'POST re-reads changed allocation despite browser values');
    $reply($body);
    check(isset($controller->start(31)['error']) && $controller->project->starts === 0, 'ready allocation requires revision from displayed form');
    $_POST['expectedResourceRevision'] = $shown['revision'];
    $body['revision'] = hash('sha256', 'new allocation B');
    $body['controller']['project_root'] = '/srv/project-b';
    $reply($body);
    check(isset($controller->start(31)['error']) && $controller->project->starts === 0, 'old form cannot approve reassigned controller directory');
    $_POST = array();
    $controller->start(31);
    check($controller->view->grmResources['controller']['project_root'] === '/srv/project-b', 'new form shows reassigned controller directory');
    $_POST = array('expectedResourceRevision' => $controller->view->grmResources['revision']);
    check($controller->start(31) === 'started' && $controller->project->starts === 1, 'current ready allocation reaches native start');
    $controller->project->visible = false;
    check($controller->start(31) === array('error' => 'denied'), 'project access enforced');
    $controller->project->visible = true;
    common::$allowed = false;
    check($controller->start(31) === array('error' => 'denied'), 'start permission enforced');
    common::$allowed = true;
    $controller->project->row->status = 'closed';
    check($controller->start(31) === array('error' => 'denied'), 'invalid native transition blocked');
    $controller->project->row->status = 'wait';
    foreach(array('instance' => 'other', 'project_id' => 32, 'grm_project_id' => $other, 'ready' => 'true',
        'revision' => '', 'settings' => (object)array()) as $field => $invalid)
    {
        $reply(array_replace($body, array($field => $invalid)));
        check(!$read()['ready'], "reject invalid response $field");
    }
    $writeLine('{"status":200}');
    check(!$read()['ready'], 'reject unterminated socket frame');
    $reply(null, 503);
    check(!$read()['ready'], 'transport failure blocks start');
    foreach(array(401, 403) as $status)
    {
        $reply(null, $status);
        check($read() === $missing, "complete rejection means no valid key (HTTP $status)");
    }
    $reply($body);
    file_put_contents($keyPath, json_encode(array_replace($key, array('token' => str_repeat('x', 43)))));
    file_put_contents("$root/31/$other.json", json_encode(array_replace($key, array('key_id' => $other))));
    check($read()['ready'], 'rotation finds active credential alongside revoked record');
    unlink("$root/31/$other.json");
    file_put_contents($keyPath, json_encode($key));
    $delivered = time();
    touch($keyPath, $delivered);
    $history = array();
    for($i = 0; $i < 8; $i++)
    {
        $id = sprintf('10000000-0000-4000-8000-%012d', $i);
        $history[] = $path = "$root/31/$id.json";
        file_put_contents($path, json_encode(array_replace($key, array('key_id' => $id, 'token' => str_repeat('z', 43)))));
        touch($path, $delivered - $i - 1);
    }
    $rejectDelay = 3500000;
    $reply($body);
    $before = $queries();
    check($read()['ready'] && $queries() === $before . 'A', 'new delivery precedes eight slow historical rejections');
    touch($history[0], $delivered + 1);
    clearstatcache();
    $before = $queries();
    check($read()['ready'] && $queries() === $before . 'RA', 'late revoked delivery tried once then confirmed key rechecked');
    $before = $queries();
    check($read()['ready'] && $queries() === $before . 'A', 'refresh rechecks confirmed key with GRM');
    unlink("$root/31/.grm-read-order");
    touch($history[1], $delivered + 2);
    touch($history[2], $delivered + 3);
    clearstatcache();
    $start = hrtime(true);
    $partial = $read();
    $seconds = (hrtime(true) - $start) / 1e9;
    check($partial === $denied && $partial !== $missing && $seconds >= 9 && $seconds < 12,
        'shared deadline reports unavailable with untried keys');
    check($read()['ready'], 'next refresh resumes partial scan and finds current key');
    foreach($history as $path) unlink($path);
    $rejectDelay = 0;
    $reply($body);
    foreach(array('instance' => 'other', 'project_id' => '031', 'key_id' => $other, 'token' => "bad\nframe") as $field => $invalid)
    {
        file_put_contents($keyPath, json_encode(array_replace($key, array($field => $invalid))));
        check(!$read()['ready'], "reject invalid key $field");
    }
    file_put_contents($keyPath, json_encode($key));
    chmod($keyPath, 0644);
    clearstatcache();
    check(!$read()['ready'], 'reject readable key file');
    chmod($keyPath, 0600);
    rename($keyPath, "$root/saved");
    symlink("$root/saved", $keyPath);
    clearstatcache();
    check(!$read()['ready'], 'reject symlink key file');
    unlink($keyPath);
    $config->grmResourceSocket = "$root/offline.sock";
    rename("$root/saved", $keyPath);
    check(!$read()['ready'], 'unreachable socket blocks native start');
    if(method_exists($controller, 'projectInitialization'))
    {
        // Exercise the real PHP F467 process bridge, with a fixture producer instead of a live factory.
        $factoryPeer = <<<'PHP'
<?php
$identity = json_decode(stream_get_contents(STDIN), true);
if($identity['instance'] !== 'fixture' || $identity['project_id'] !== 31 || $identity['principal'] !== 'fixture-user') exit(1);
$state = end($argv) === 'read' || $identity['previous_request_id'] === 'previous' ? 'published' : 'allocating_resources';
echo json_encode(array('status' => $state, 'request_id' => 'previous'));
PHP;
        file_put_contents("$root/producer", '#!' . PHP_BINARY . "\n" . $factoryPeer);
        chmod("$root/producer", 0700);
        $config->projectInitialization = array('instance' => 'fixture', 'root' => $root, 'python' => "$root/producer",
            'factory' => "$root/fixture", 'errorLog' => "$root/producer.log");
        $_POST = array();
        check($controller->start(31) === 'form' && $controller->view->previousRequestID === 'previous'
            && $controller->view->initializationOnly && !$controller->view->grmResources['ready'], 'published F467 request remains available for confirmation');
        $_POST = array('initialization' => '1');
        check($controller->start(31)['initialization']['status'] === 'allocating_resources', 'F467 accepts pending operation when resources are offline');
        $controller->post->confirmNewSettings = '1';
        $controller->post->previousRequestID = 'previous';
        check($controller->start(31)['initialization']['status'] === 'published' && $controller->project->starts === 1,
            'F467 confirmation forwards original request and avoids native mutation');
        $config->projectInitialization['instance'] = 'other';
        check(isset($controller->start(31)['error']), 'mismatched F467 instance rejected');
        unset($config->projectInitialization);
    }
    else
    {
        $config->projectInitialization = array('instance' => 'fixture');
        check(isset($controller->start(31)['error']), 'inert F467 config cannot bypass native resource check');
        unset($config->projectInitialization);
    }
    unset($config->grmResourceSocket);
    check($controller->start(31) === 'started' && $controller->project->starts === 2, 'unconfigured native behavior');
}
finally
{
    if(!posix_seteuid(0)) throw new RuntimeException('fixture cleanup identity');
    if(is_resource($peer)) { proc_terminate($peer); proc_close($peer); }
    foreach(array_merge($history ?? array(), array($keyPath, "$root/31/$other.json", "$root/31/.grm-read-order",
        "$root/saved", "$root/peer.json", "$root/queries", "$root/producer", "$root/producer.log", $socket)) as $path)
        if(is_link($path) || file_exists($path)) unlink($path);
    if(is_dir("$root/31")) rmdir("$root/31");
    rmdir($root);
    rmdir("$relay/endpoint");
    rmdir($relay);
}
