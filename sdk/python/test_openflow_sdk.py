"""Unit tests for OpenFlow Platform v3 Python SDK."""

from __future__ import annotations

import json
import sys
import time
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from openflow_sdk import (  # noqa: E402
    parse_cloud_event,
    sign_actor_headers,
    sign_webhook_body,
    verify_actor_headers,
    verify_webhook_signature,
)


class OpenFlowPythonSdkTest(unittest.TestCase):
    def test_actor_headers_roundtrip_and_tamper_rejection(self) -> None:
        now = 1_765_180_800
        headers = sign_actor_headers(
            "admin",
            "admin:seveno",
            "admin",
            "gw_secret_123",
            email="seveno@example.com",
            tenant="acme",
            permissions=["articles", "plugins"],
            timestamp=now,
        )
        actor = verify_actor_headers(headers, "gw_secret_123", now=now + 10)
        self.assertIsNotNone(actor)
        assert actor is not None
        self.assertTrue(actor.is_admin)
        self.assertEqual(actor.actor_id, "admin:seveno")
        self.assertEqual(actor.tenant, "acme")
        self.assertEqual(actor.permissions, ("articles", "plugins"))

        # Tampering with role must fail
        tampered = dict(headers)
        tampered["X-OpenFlow-Role"] = "guest"
        self.assertIsNone(verify_actor_headers(tampered, "gw_secret_123", now=now + 10))

        # Expired timestamp (>300s) must fail
        self.assertIsNone(verify_actor_headers(headers, "gw_secret_123", now=now + 301))

    def test_webhook_signature_and_cloudevent_parsing(self) -> None:
        now = int(time.time())
        raw = json.dumps(
            {
                "specversion": "1.0",
                "id": "evt_demo_01",
                "source": "plugin:payflow-commerce",
                "type": "commerce.order.paid",
                "time": "2026-12-08T08:00:00Z",
                "tenant_id": "default",
                "idempotency_key": "idem_01",
                "data": {"order_no": "ORD-1", "amount": 99},
            },
            ensure_ascii=False,
        ).encode("utf-8")

        ts, sig = sign_webhook_body(raw, "wh_secret", timestamp=now)
        headers = {"X-OpenFlow-Timestamp": ts, "X-OpenFlow-Signature": sig}

        self.assertTrue(verify_webhook_signature(headers, raw, "wh_secret", now=now + 5))
        self.assertFalse(verify_webhook_signature(headers, raw + b" ", "wh_secret", now=now + 5))
        self.assertFalse(verify_webhook_signature(headers, raw, "wrong_secret", now=now + 5))

        ev = parse_cloud_event(raw)
        self.assertEqual(ev.type, "commerce.order.paid")
        self.assertEqual(ev.idempotency_key, "idem_01")
        self.assertEqual(ev.data["order_no"], "ORD-1")


if __name__ == "__main__":
    unittest.main()
