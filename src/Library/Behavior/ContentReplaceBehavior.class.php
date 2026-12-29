<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK IT ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006-2014 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------
namespace Behavior;
/**
 * 系统行为扩展：模板内容输出替换
 */
class ContentReplaceBehavior {

    // 行为扩展的执行入口必须是run
    public function run(&$content){
        $content = $this->templateContentReplace($content);
    }

    /**
     * 模板内容替换
     * @access protected
     * @param string $content 模板内容
     * @return string
     */
    protected function templateContentReplace($content) {
        // 系统默认的特殊变量替换
        $replace =  array(
            '__ROOT__'      =>  __ROOT__,       // 当前网站地址
            '__APP__'       =>  __APP__,        // 当前应用地址
            '__MODULE__'    =>  __MODULE__,
            '__ACTION__'    =>  __ACTION__,     // 当前操作地址
            '__SELF__'      =>  __SELF__,       // 当前页面地址
            '__CONTROLLER__'=>  __CONTROLLER__,
            '__URL__'       =>  __CONTROLLER__,
            '__PUBLIC__'    =>  injecCdntUrl() . __ROOT__.'/Public',// 站点公共目录
            '__QS_REGISTER_JS_TAG_BEGIN__' => C('QS_REGISTER_JS_TAG_BEGIN'), // 注入扩展包js链接开始标签
            '__QS_REGISTER_JS_TAG_END__' => C('QS_REGISTER_JS_TAG_END'), // 注入扩展包js链接结束标签
            '__QS_REGISTER_CSS_TAG_BEGIN__' => C('QS_REGISTER_CSS_TAG_BEGIN'), // 注入扩展包css链接开始标签
            '__QS_REGISTER_CSS_TAG_END__' => C('QS_REGISTER_CSS_TAG_END'), // 注入扩展包css链接结束标签
            '__QS_REGISTER_BODY_TAG_BEGIN__' => C('QS_REGISTER_BODY_TAG_BEGIN'), // 注入扩展包body底部html开始标签
            '__QS_REGISTER_BODY_TAG_END__' => C('QS_REGISTER_BODY_TAG_END'), // 注入扩展包body底部html结束标签
        );
        // 允许用户自定义模板的字符串替换
        // 触发处硬性拒绝：含 PHP/ASP 脚本标签的替换值会被直接写进渲染输出，不管来源是 config.php 还是 qs_config 都不放过
        if(is_array(C('TMPL_PARSE_STRING')) ){
            foreach(C('TMPL_PARSE_STRING') as $tplKey => $tplVal){
                // 非字符串值不进 str_replace（数组会被转成 "Array" 并报 Warning）；含脚本标签的拒绝
                if(!is_string($tplVal)){
                    continue;
                }
                if(strpos($tplVal, '<?') !== false || strpos($tplVal, '<%') !== false){
                    continue;
                }
                $replace[$tplKey] = $tplVal;
            }
        }
        $content = str_replace(array_keys($replace),array_values($replace),$content);
        return $content;
    }

}