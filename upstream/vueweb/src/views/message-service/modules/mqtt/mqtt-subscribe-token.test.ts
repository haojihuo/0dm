import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mqttCredentialRefreshDelayMs, parseMqttSubscribeToken } from './mqtt-subscribe-token';

test('接受只订本人主题的短期凭证', () => {
  assert.deepEqual(
    parseMqttSubscribeToken({
      username: 'u_1001',
      password: 'signed',
      expiresin: 3600,
      topic: 'admin/push/1001',
      url: 'wss://crontab.jdyclouds.com/mqtt',
    }),
    {
      username: 'u_1001',
      password: 'signed',
      expiresIn: 3600,
      topic: 'admin/push/1001',
      url: 'wss://crontab.jdyclouds.com/mqtt',
    },
  );
});

test('拒绝通配、别人可写的多级主题和空口令', () => {
  assert.equal(
    parseMqttSubscribeToken({ username: 'u', password: 'p', expiresin: 60, topic: 'admin/push/#' }),
    null,
  );
  assert.equal(
    parseMqttSubscribeToken({ username: 'u', password: 'p', expiresin: 60, topic: 'admin/push/+' }),
    null,
  );
  assert.equal(
    parseMqttSubscribeToken({
      username: 'u',
      password: 'p',
      expiresin: 60,
      topic: 'admin/push/1001/extra',
    }),
    null,
  );
  assert.equal(
    parseMqttSubscribeToken({
      username: 'u',
      password: '',
      expiresin: 60,
      topic: 'admin/push/1001',
    }),
    null,
  );
  assert.equal(
    parseMqttSubscribeToken({
      username: 'u',
      password: 'p',
      expiresin: 0,
      topic: 'admin/push/1001',
    }),
    null,
  );
});

test('非 ws 地址丢弃，改由环境变量兜底', () => {
  const token = parseMqttSubscribeToken({
    username: 'u_1001',
    password: 'signed',
    expiresIn: '120',
    topic: 'admin/push/1001',
    url: 'https://crontab.jdyclouds.com/mqtt',
  });
  assert.equal(token?.url, '');
  assert.equal(token?.expiresIn, 120);
});

test('长有效期提前 1 分钟续签，10 秒以内提前一半', () => {
  assert.equal(mqttCredentialRefreshDelayMs(3600), 3_540_000);
  assert.equal(mqttCredentialRefreshDelayMs(10), 5_000);
  assert.equal(mqttCredentialRefreshDelayMs(1), 500);
});
