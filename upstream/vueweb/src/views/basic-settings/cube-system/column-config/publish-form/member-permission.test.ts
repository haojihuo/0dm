import assert from 'node:assert/strict';
import { test } from 'node:test';
import { memberPermissionAfterPickerConfirm, publishScopeMemberIds } from './member-permission';

test('confirming the only app member keeps a fixed list', () => {
  const confirmed = memberPermissionAfterPickerConfirm([{ id: '21', name: 'dot测试成员20' }]);
  assert.equal(confirmed.memberScope, 'custom');
  assert.deepEqual(publishScopeMemberIds(confirmed.memberScope, confirmed.members), [21]);
});

test('confirming every current app member still keeps their ids', () => {
  const confirmed = memberPermissionAfterPickerConfirm([{ id: '21' }, { id: '22' }]);
  assert.equal(confirmed.memberScope, 'custom');
  assert.deepEqual(publishScopeMemberIds(confirmed.memberScope, confirmed.members), [21, 22]);
});

test('all members mode publishes an empty id list', () => {
  assert.deepEqual(publishScopeMemberIds('all', [{ id: '21' }]), []);
});
