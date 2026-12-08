import assert from 'node:assert/strict';
import test from 'node:test';
import {
  parseCloudEvent,
  signActorHeaders,
  signWebhookBody,
  verifyActorHeaders,
  verifyWebhookSignature,
} from './openflow-sdk.ts';

test('ForwardAuth actor headers roundtrip & tamper/expiry rejection', () => {
  const now = 1_765_180_800;
  const headers = signActorHeaders(
    {
      actorType: 'admin',
      actorId: 'admin:seveno',
      role: 'admin',
      email: 'seveno@example.com',
      tenant: 'acme',
      permissions: ['articles', 'plugins'],
    },
    'gw_secret_123',
    now,
  );

  const actor = verifyActorHeaders(headers, 'gw_secret_123', { now: now + 15 });
  assert.ok(actor);
  assert.equal(actor.isAdmin, true);
  assert.equal(actor.actorId, 'admin:seveno');
  assert.equal(actor.tenant, 'acme');
  assert.deepEqual(actor.permissions, ['articles', 'plugins']);

  // Tamper role
  assert.equal(
    verifyActorHeaders({ ...headers, 'X-OpenFlow-Role': 'guest' }, 'gw_secret_123', { now: now + 15 }),
    null,
  );

  // Expired beyond 300s
  assert.equal(verifyActorHeaders(headers, 'gw_secret_123', { now: now + 301 }), null);
});

test('EventBus webhook signature verification & CloudEvent parsing', () => {
  const now = Math.floor(Date.now() / 1000);
  const raw = JSON.stringify({
    specversion: '1.0',
    id: 'evt_ts_01',
    source: 'plugin:websflow-builder',
    type: 'landing.form.submitted',
    time: '2026-12-08T08:00:00Z',
    tenant_id: 'default',
    idempotency_key: 'idem_ts_01',
    data: { slug: 'launch', email: 'lead@example.com' },
  });

  const signed = signWebhookBody(raw, 'wh_secret', now);
  const headers = {
    'X-OpenFlow-Timestamp': signed.timestamp,
    'X-OpenFlow-Signature': signed.signature,
  };

  assert.equal(verifyWebhookSignature(headers, raw, 'wh_secret', { now: now + 5 }), true);
  assert.equal(verifyWebhookSignature(headers, `${raw} `, 'wh_secret', { now: now + 5 }), false);
  assert.equal(verifyWebhookSignature(headers, raw, 'wrong_secret', { now: now + 5 }), false);

  const ev = parseCloudEvent<{ slug: string; email: string }>(raw);
  assert.equal(ev.type, 'landing.form.submitted');
  assert.equal(ev.data.slug, 'launch');
});
