(() => {
  'use strict';
  const checkReasons = { participation_required: '该用户尚未接取本期任务。',
    provider_unavailable: '无法检查此条件，请检查配置。',
    policy_unavailable: '所选 Lua 策略暂不可用。',
    runtime_unavailable: 'Lua 执行器暂不可用，请检查运行设置。',
    task_unavailable: '该任务当前不可用。',
    history_coverage_unverified: '缺少当期历史证据，暂无法判定。',
    criteria_unknown: '暂时无法核验条件。',
    definition_changed: '定义已变更。',
    definition_disabled: '定义已停用或发布者无管理权限。',
    policy_changed: '判定策略已变更。',
    transaction_retry: '数据库暂时繁忙。',
    canvas_period_unavailable: '该画板上还没有指定的期数。',
    post_scope_unavailable: '所选标签或讨论已不存在，或访客无法查看。',
    registration_date_unavailable: '该用户的注册日期暂不可用。',
    post_likes_unavailable: '论坛点赞功能暂不可用。',
    graduation_achievement_unavailable: '请选择一项已发布的新人达标成就。' };
  window.ExtCommunity.taskCheckReason = code => Object.hasOwn(checkReasons, code) ? checkReasons[code] : '';
})();
module.exports = {};
