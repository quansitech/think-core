<?php
namespace Behavior;

/**
 * 禁用代码生成器（后台 Coder 控制器）
 *
 * 15 线脚手架的 CoderController 已自行禁用功能入口：index/generate/save/
 * coderLog/edit 均返回「代码生成器功能暂不可用，CoderProxy 组件缺失」
 * error 提示，仅 delete（清理 coder_log 日志记录）仍可执行。
 * 本行为在框架层统一兜底，防止脚手架之外的同名自定义控制器绕过脚手架
 * 自身的禁用逻辑；合并后 delete 亦不可用，提示形态统一为控制器不存在（404）。
 *
 * 挂载在 action_begin 标签，由 Think\Controller::__construct() 触发，
 * 无论控制器继承 QsController 还是直接继承 Think\Controller 都会被拦截。
 */
class CoderBehavior {

    public function run(&$params) {
        if(!$this->isBackendCoder()){
            return;
        }

        E(L('_MODULE_NOT_EXIST_') . ':' . CONTROLLER_NAME);
    }

    //仅后台模块的 Coder 控制器，避免误伤同名前台/接口控制器
    private function isBackendCoder() {
        if(strcasecmp(CONTROLLER_NAME, 'Coder') !== 0){
            return false;
        }

        return in_array(strtolower(MODULE_NAME), (array)C('BACKEND_MODULE'), true);
    }
}
