import type { PublishMemberScope } from './types';

/** 成员选择弹窗确认的是固定名单。人数等于当前应用成员时也不改成动态全部成员。 */
export function memberPermissionAfterPickerConfirm<T>(members: T[]): {
  memberScope: PublishMemberScope;
  members: T[];
} {
  return { memberScope: 'custom', members };
}

/** custom 提交所选账号；all 不带具体账号。 */
export function publishScopeMemberIds(
  memberScope: PublishMemberScope,
  members: Array<{ id: string }>,
): number[] {
  if (memberScope !== 'custom') return [];
  return members.map((member) => Number(member.id)).filter((id) => Number.isFinite(id) && id > 0);
}
