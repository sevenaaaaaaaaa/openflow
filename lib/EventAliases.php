<?php
declare(strict_types=1);
/**
 * 事件别名与统一触发器清单（轻量，不依赖 admin/config.php）。
 *
 * A4：事件命名只加别名映射、不重命名。这里只做等价判断与清单，任何执行路径
 * 需要它时都不必拉起完整事件字典（EventDictionary 依赖 config/CdpSystem）。
 */
class EventAliases {
    /**
     * 事件别名组（同组内任一名称触发时，监听同组另一名称的触发器都能命中）。
     *
     * @return array<string,list<string>>
     */
    public static function aliasGroups(): array {
        return [
            'registration' => ['member_register', 'user_register', 'register', 'user_registered'],
            'purchase'     => ['purchase', 'course_buy'],
            'subscription' => ['subscribe', 'newsletter_subscribed'],
        ];
    }

    /** @return list<string> 与 $event 同义的全部事件名（含自身；自动去掉 flow_ 前缀） */
    public static function aliasesOf(string $event): array {
        $ev = trim($event);
        if (str_starts_with($ev, 'flow_')) $ev = substr($ev, 5);
        if ($ev === '') return [];
        foreach (self::aliasGroups() as $group) {
            if (in_array($ev, $group, true)) return $group;
        }
        return [$ev];
    }

    /** 判断两个事件/触发器名是否等价（相等或属于同一别名组）。 */
    public static function sameEvent(string $a, string $b): bool {
        $na = trim($a);
        $nb = trim($b);
        if (str_starts_with($na, 'flow_')) $na = substr($na, 5);
        if (str_starts_with($nb, 'flow_')) $nb = substr($nb, 5);
        if ($na === '' || $nb === '') return false;
        if ($na === $nb) return true;
        return in_array($nb, self::aliasesOf($na), true);
    }

    /**
     * 各形态 UI 暴露的统一触发器清单（自动化 / 画布 / Copilot 共用同一份清单）。
     * 别名不重复列出，通过 sameEvent() 自动兼容历史命名。
     *
     * @return array<string,string> trigger_key => 中文标签
     */
    public static function canonicalTriggerList(): array {
        return [
            'form_submit'      => '表单提交',
            'member_register'  => '用户注册',
            'purchase'         => '购买成功',
            'subscribe'        => '订阅 / 邮件订阅',
            'nps_submit'       => 'NPS 评分',
            'page_view'        => '页面访问',
            'article_view'     => '文章浏览',
            'element_click'    => '元素点击',
            'download'         => '资料下载',
            'course_enroll'    => '课程报名',
            'course_start'     => '开始课程',
            'lesson_complete'  => '完成课时',
            'course_complete'  => '课程学完',
            'role_selected'    => '选择角色',
            'tool_use'         => '使用工具',
            'segment_enter'    => '进入分群',
            'segment_exit'     => '退出分群',
            'refund'           => '订单退款',
            'crm_stage_change' => 'CRM 阶段变更',
            'event_register'   => '活动报名',
        ];
    }
}
