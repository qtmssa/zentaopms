<?php
/** Receive a project credential through the authenticated ZenTao v1 API. */
class projectGrmKeyEntry extends entry
{
    public function post($nativeID)
    {
        $account = $this->config->grmKeyAccount ?? '';
        $instance = $this->config->grmKeyInstance ?? '';
        if($account === '' || $instance === '' || $account !== ($this->app->user->account ?? null)
            || $account === 'guest' || commonModel::isTutorialMode()) return $this->sendError(403, 'Access not allowed');

        $body = $this->requestBody;
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';
        if(!is_object($body) || count(get_object_vars($body)) !== 5 || !isset($body->project_id, $body->instance, $body->grm_project_id, $body->key_id, $body->token)
            || !preg_match('/^[1-9][0-9]{0,9}$/D', $nativeID) || (int)$nativeID > 2147483647
            || !(is_int($body->project_id) || is_string($body->project_id)) || (string)$body->project_id !== (string)$nativeID
            || !is_string($body->grm_project_id) || !preg_match($uuid, $body->grm_project_id)
            || !is_string($body->key_id) || !preg_match($uuid, $body->key_id)
            || !is_string($body->token) || !preg_match('/^[!-~]{1,4096}$/D', $body->token))
            return $this->sendError(400, 'Invalid GRM key delivery');
        if($body->instance !== $instance) return $this->sendError(403, 'Access not allowed');

        $active = $this->dao->select('id')->from(TABLE_USER)->where('account')->eq($account)->andWhere('deleted')->eq('0')->fetch();
        $company = $this->loadModel('company')->getFirst();
        if(!$active || !$company) return $this->sendError(403, 'Access not allowed');
        $this->app->company = $company;
        $this->app->user = clone $this->app->user;
        $this->app->user->admin = str_contains((string)$company->admins, ",$account,");
        $rights = $this->loadModel('user')->authorize($account);
        $this->app->user->rights = $rights;
        $projectModel = $this->loadModel('project');
        $project = $projectModel->getByID((int)$nativeID, 'project');
        if(!$project || !empty($project->deleted) || $project->type !== 'project' || (int)$project->id !== (int)$nativeID)
            return $this->sendError(404, 'Project not found');
        $this->app->user->view = $this->user->grantUserView($account, $rights['acls'] ?? array(), $rights['projects'] ?? '', true);
        if(!commonModel::getUserPriv('project', 'view', $project) || !$projectModel->checkPriv($project->id))
            return $this->sendError(403, 'Access not allowed');

        $record = array('instance' => $instance, 'project_id' => $body->project_id, 'grm_project_id' => $body->grm_project_id,
                        'key_id' => $body->key_id, 'token' => $body->token);
        $status = $this->storeKey($record);
        if($status === 409) return $this->sendError(409, 'GRM key binding conflict');
        if($status !== 200) return $this->sendError(503, 'Private storage unavailable');
        unset($record['token']);
        $record['sha256'] = hash('sha256', $body->token);
        return $this->send(200, $record);
    }

    private function storeKey(array $record): int
    {
        $root = $this->config->grmKeyPrivateRoot ?? '';
        $web = realpath($this->app->wwwRoot);
        if(!$web || !$root || realpath($root) !== $root || $root === $web || str_starts_with($root, $web . DIRECTORY_SEPARATOR)
            || !is_dir($root) || (fileperms($root) & 0077) !== 0) return 503;
        $dir = $root . '/' . $record['project_id'];
        if(!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) return 503;
        if(realpath($dir) !== $dir || (fileperms($dir) & 0077) !== 0) return 503;
        $path = $dir . '/' . $record['key_id'] . '.json';
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $stage = @tempnam($dir, '.incoming-');
        if($stage === false) return 503;
        try
        {
            if(dirname($stage) !== $dir || !@chmod($stage, 0600) || @file_put_contents($stage, $json) !== strlen($json)) return 503;
            /* Publish only complete records. Concurrent or late deliveries cannot replace a key. */
            if(@link($stage, $path)) return 200;
            if(is_link($path) || !is_file($path) || (fileperms($path) & 0077) !== 0) return 503;
            $existing = @file_get_contents($path);
            if($existing === false) return 503;
            return hash_equals($existing, $json) ? 200 : 409;
        }
        finally
        {
            @unlink($stage);
        }
    }
}
