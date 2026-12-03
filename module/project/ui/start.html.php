<?php
declare(strict_types=1);
/**
 * The start view file of project module of ZenTaoPMS.
 * @copyright   Copyright 2009-2023 禅道软件（青岛）集团有限公司(ZenTao Software (Qingdao) Co., Ltd. www.zentao.net)
 * @license     ZPL(https://zpl.pub/page/zplv12.html) or AGPL(https://www.gnu.org/licenses/agpl-3.0.en.html)
 * @author      Shujie Tian<tianshujie@easycorp.ltd>
 * @package     project
 * @link        https://www.zentao.net
 */
namespace zin;

modalHeader();
if(isset($grmResources))
{
    $grmRows = array(div($grmResources['message']));
    if(isset($grmResources['groups']))
    {
        $grmRows[] = div('GRM 项目 ID：' . $grmResources['project']);
        $grmRows[] = div('分配版本：' . $grmResources['revision']);
        if(isset($grmResources['controller']))
        {
            $grmRows[] = div('总控节点：' . $grmResources['controller']['node_id']);
            $grmRows[] = div('总控项目目录：' . $grmResources['controller']['project_root']);
        }
        else $grmRows[] = div('尚未分配总控节点和项目目录。');
        foreach(array('models' => '模型', 'servers' => '服务器', 'tools' => '工具', 'repositories' => '仓库') as $group => $label)
        {
            $ids = $grmResources['groups'][$group];
            $grmRows[] = div($label . ' ID：' . ($ids ? implode('、', $ids) : '未分配'));
        }
        if($grmResources['repository'] !== '') $grmRows[] = div('入口仓库：' . $grmResources['repository']);
    }
    div(setClass('mb-3 break-words'), $grmRows);
    if(!$grmResources['ready'] && empty($initializationOnly))
    {
        render();
        return;
    }
}
if(!empty($initializationOnly))
{
    formPanel
    (
        div('启动后，项目会在资源分配完成时开始初始化。'),
        !empty($grmResources['ready']) ? formHidden('expectedResourceRevision', $grmResources['revision']) : null,
        $previousRequestID ? formHidden('previousRequestID', $previousRequestID) : null,
        $previousRequestID ? checkbox(set::name('confirmNewSettings'), set::value('1'),
            set::text('设置已变更，以当前设置重新发起初始化')) : null,
        input(set::type('hidden'), set::name('initialization'), set::value('1'))
    );
    render();
    return;
}
formPanel
(
    !empty($grmResources['ready']) ? formHidden('expectedResourceRevision', $grmResources['revision']) : null,
    formGroup
    (
        set::width('1/2'),
        set::label($lang->project->realBegan),
        set::name('realBegan'),
        set::control('date'),
        set::value(helper::today())
    ),
    formGroup
    (
        set::label($lang->comment),
        editor
        (
            set::name('comment'),
            set::rows('6')
        )
    )
);
hr();
history(set::objectID($project->id));

/* ====== Render page ====== */
render();
