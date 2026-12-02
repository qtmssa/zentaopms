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
if(!empty($initializationOnly))
{
    formPanel
    (
        div('启动后，项目会在资源分配完成时开始初始化。'),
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
