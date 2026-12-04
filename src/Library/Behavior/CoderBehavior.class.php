<?php
namespace Behavior;

/**
 * 禁用代码生成器（后台 Coder 控制器）
 *
 * 该功能已从脚手架移除，「常见业务模块生成」不再对外提供，
 * 后台遗留的 CoderController 直接对外表现为控制器不存在。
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
