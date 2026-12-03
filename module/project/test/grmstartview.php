<?php
declare(strict_types=1);
namespace zin;

/* Capture the actual start template's widget arguments without a database or an authenticated web session. */
if(PHP_SAPI !== 'cli') exit;
function modalHeader() {}
function setClass($class) {}
function render() {}
function hr() {}
function history(...$args) {}
function div(...$args) { $GLOBALS['rows'][] = $args; return $args; }
function formPanel(...$children) { $GLOBALS['forms'][] = $children; }
function formGroup(...$args) { return $args; }
function editor(...$args) { return $args; }
function formHidden(...$args) { return $args; }
function checkbox(...$args) { return $args; }
function input(...$args) { return $args; }
class set { public static function __callStatic($name, $args) { return array($name => $args); } }
class helper { public static function today() { return '2026-12-03'; } }

function widgets(?array $grmResources, bool $initializationOnly = false): array
{
    $GLOBALS['rows'] = $GLOBALS['forms'] = array();
    $project = (object)array('id' => 31);
    $lang = (object)array('comment' => 'comment', 'project' => (object)array('realBegan' => 'realBegan'));
    $previousRequestID = 'previous';
    include dirname(__DIR__) . '/ui/start.html.php';
    return array(json_encode($GLOBALS['rows']), json_encode($GLOBALS['forms']));
}
function expect(bool $ok, string $case): void
{
    if(!$ok) throw new \RuntimeException($case);
    echo "PASS $case\n";
}

$groups = array('models' => array('model-one', 'model-two'), 'servers' => array('server-one'), 'tools' => array('tool-one'), 'repositories' => array('entry'));
$snapshot = array('ready' => true, 'message' => 'ready', 'project' => 'grm-project', 'revision' => 'revision',
    'repository' => 'https://github.com/example/project', 'groups' => $groups, 'controller' => array('node_id' => 'server-one', 'project_root' => '/srv/fixture'));
list($rows, $form) = widgets($snapshot);
expect(str_contains(stripslashes($rows), '/srv/fixture'), 'start view shows the controller project directory');
foreach(array_merge(...array_values($groups)) as $id) expect(str_contains($rows, $id), "native start view shows $id");
expect(str_contains($form, 'expectedResourceRevision') && str_contains($form, 'revision'), 'ready form binds displayed revision');
expect(str_contains($form, 'realBegan') && str_contains($form, 'comment'), 'ready native form keeps date and comment');
$snapshot['ready'] = false;
list($rows, $form) = widgets($snapshot);
expect(str_contains($rows, 'server-one') && $form === '[]', 'pending native view shows allocation without submit');
list(, $form) = widgets(null);
expect(str_contains($form, 'realBegan') && !str_contains($form, 'grm-project'), 'unconfigured native form');
if(is_file(dirname(__DIR__) . '/initializationbridge.php'))
{
    list($rows, $form) = widgets($snapshot, true);
    expect(str_contains($rows, 'server-one') && str_contains($form, 'confirmNewSettings') && str_contains($form, 'previous')
        && !str_contains($form, 'realBegan'), 'pending F467 form retains confirmation and displayed resources');
}
