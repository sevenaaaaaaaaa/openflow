"""OpenFlow Platform v3 Python SDK (zero third-party dependencies, Python 3.9+).

Provides exact protocol parity with OpenFlow's PHP core:
  - ForwardAuth header verification (`lib/FamilyBridge.php` / `api/internal-auth.php`)
  - CloudEvents 1.0 EventBus webhook verification (`lib/EventBus.php`)
  - Outbound signed HTTP & Client PAT pairing helpers
"""

from __future__ import annotations

import hashlib
import hmac
import json
import os
import time
import urllib.error
import urllib.request
from collections.abc import Mapping
from dataclasses import dataclass, field
from typing import Any


@dataclass(frozen=True)
class OpenFlowActor:
    """Verified unified principal forwarded by OpenFlow Caddy/Nginx gateway."""

    actor_type: str
    actor_id: str
    email: str = ""
    role: str = "member"
    tenant: str = "default"
    permissions: tuple[str, ...] = field(default_factory=tuple)

    @property
    def is_admin(self) -> bool:
        return self.actor_type == "admin"


@dataclass(frozen=True)
class CloudEvent:
    """Parsed OpenFlow EventBus CloudEvents 1.0 envelope."""

    id: str
    source: str
    type: str
    time: str
    tenant_id: str
    idempotency_key: str
    data: dict[str, Any]
    specversion: str = "1.0"


def _normalize_headers(headers: Mapping[str, str]) -> dict[str, str]:
    return {str(k).lower(): str(v) for k, v in headers.items()}


def sign_actor_headers(
    actor_type: str,
    actor_id: str,
    role: str,
    secret: str,
    *,
    email: str = "",
    tenant: str = "default",
    permissions: list[str] | tuple[str, ...] = (),
    timestamp: int | None = None,
) -> dict[str, str]:
    """Build ForwardAuth headers matching `FamilyBridge::buildActorHeaders()`."""
    ts = str(int(time.time()) if timestamp is None else int(timestamp))
    canonical = "\n".join([ts, actor_type, actor_id, role, tenant])
    sig = "sha256=" + hmac.new(secret.encode("utf-8"), canonical.encode("utf-8"), hashlib.sha256).hexdigest()
    return {
        "X-OpenFlow-Actor-Type": actor_type,
        "X-OpenFlow-Actor-Id": actor_id,
        "X-OpenFlow-User-Email": email,
        "X-OpenFlow-Role": role,
        "X-OpenFlow-Tenant": tenant,
        "X-OpenFlow-Permissions": ",".join(str(p) for p in permissions),
        "X-OpenFlow-Timestamp": ts,
        "X-OpenFlow-Signature": sig,
    }


def _normalize_secrets(secret: str | list[str] | tuple[str, ...], prev_secret: str = "") -> list[str]:
    candidates: list[str] = []
    if isinstance(secret, str):
        if secret.strip():
            candidates.append(secret.strip())
    else:
        for item in secret:
            s = str(item).strip()
            if s:
                candidates.append(s)
    if prev_secret.strip():
        candidates.append(prev_secret.strip())
    return list(dict.fromkeys(candidates))


def verify_actor_headers(
    headers: Mapping[str, str],
    secret: str | list[str] | tuple[str, ...],
    *,
    prev_secret: str = "",
    skew: int = 300,
    now: int | None = None,
) -> OpenFlowActor | None:
    """Verify ForwardAuth headers from OpenFlow gateway (supports dual-active secret rotation).

    Returns an `OpenFlowActor` on success, or `None` if signature/timestamp is invalid.
    """
    secrets = _normalize_secrets(secret, prev_secret)
    if not secrets:
        return None
    norm = _normalize_headers(headers)
    ts_str = norm.get("x-openflow-timestamp", "").strip()
    sig = norm.get("x-openflow-signature", "").strip()
    if not ts_str or not sig:
        return None
    try:
        ts_val = int(ts_str)
    except ValueError:
        return None

    current = int(time.time()) if now is None else int(now)
    if abs(current - ts_val) > skew:
        return None

    actor_type = norm.get("x-openflow-actor-type", "")
    actor_id = norm.get("x-openflow-actor-id", "")
    role = norm.get("x-openflow-role", "")
    tenant = norm.get("x-openflow-tenant", "")

    canonical = "\n".join([ts_str, actor_type, actor_id, role, tenant])
    matched = False
    for sec in secrets:
        expected = "sha256=" + hmac.new(sec.encode("utf-8"), canonical.encode("utf-8"), hashlib.sha256).hexdigest()
        if hmac.compare_digest(expected, sig):
            matched = True
            break
    if not matched:
        return None

    raw_perms = norm.get("x-openflow-permissions", "")
    perms = tuple(p.strip() for p in raw_perms.split(",") if p.strip())
    return OpenFlowActor(
        actor_type=actor_type,
        actor_id=actor_id,
        email=norm.get("x-openflow-user-email", ""),
        role=role,
        tenant=tenant or "default",
        permissions=perms,
    )


def sign_webhook_body(raw_body: bytes | str, secret: str, *, timestamp: int | None = None) -> tuple[str, str]:
    """Compute `(timestamp, signature)` matching `EventBus::deliverHttp()` and `FamilyBridge::request()`."""
    body_bytes = raw_body.encode("utf-8") if isinstance(raw_body, str) else raw_body
    ts = str(int(time.time()) if timestamp is None else int(timestamp))
    payload = f"{ts}.".encode() + body_bytes
    sig = "sha256=" + hmac.new(secret.encode("utf-8"), payload, hashlib.sha256).hexdigest()
    return ts, sig


def verify_webhook_signature(
    headers: Mapping[str, str],
    raw_body: bytes | str,
    secret: str | list[str] | tuple[str, ...],
    *,
    prev_secret: str = "",
    skew: int = 300,
    now: int | None = None,
) -> bool:
    """Verify HMAC-SHA256 signature on incoming EventBus / FamilyBridge HTTP deliveries."""
    secrets = _normalize_secrets(secret, prev_secret)
    if not secrets:
        return False
    norm = _normalize_headers(headers)
    ts_str = norm.get("x-openflow-timestamp", "").strip()
    sig = norm.get("x-openflow-signature", "").strip()
    if not ts_str or not sig:
        return False
    try:
        ts_val = int(ts_str)
    except ValueError:
        return False

    current = int(time.time()) if now is None else int(now)
    if abs(current - ts_val) > skew:
        return False

    for sec in secrets:
        _, expected = sign_webhook_body(raw_body, sec, timestamp=ts_val)
        if hmac.compare_digest(expected, sig):
            return True
    return False


def parse_cloud_event(raw_body: bytes | str) -> CloudEvent:
    """Decode a CloudEvents 1.0 JSON payload delivered by OpenFlow EventBus."""
    text = raw_body.decode("utf-8") if isinstance(raw_body, bytes) else raw_body
    obj = json.loads(text)
    if not isinstance(obj, dict):
        raise ValueError("CloudEvent payload must be a JSON object")
    data = obj.get("data")
    return CloudEvent(
        specversion=str(obj.get("specversion", "1.0")),
        id=str(obj.get("id", "")),
        source=str(obj.get("source", "")),
        type=str(obj.get("type", "")),
        time=str(obj.get("time", "")),
        tenant_id=str(obj.get("tenant_id", "default")),
        idempotency_key=str(obj.get("idempotency_key", "")),
        data=data if isinstance(data, dict) else {},
    )


class OpenFlowClient:
    """Lightweight stdlib HTTP client for calling OpenFlow plugin & core APIs."""

    def __init__(
        self,
        base_url: str,
        *,
        token: str = "",
        secret: str = "",
        tenant: str = "default",
        timeout: float = 10.0,
    ) -> None:
        self.base_url = base_url.rstrip("/")
        self.token = token
        self.secret = secret
        self.tenant = tenant
        self.timeout = timeout

    def request(
        self,
        method: str,
        path: str,
        payload: dict[str, Any] | None = None,
        *,
        idempotency_key: str = "",
    ) -> dict[str, Any]:
        url = f"{self.base_url}/{path.lstrip('/')}"
        raw = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8") if payload is not None else b""
        headers: dict[str, str] = {
            "Accept": "application/json",
            "X-OpenFlow-Tenant": self.tenant,
        }
        if payload is not None:
            headers["Content-Type"] = "application/json; charset=utf-8"
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        if idempotency_key:
            headers["X-Idempotency-Key"] = idempotency_key
        if self.secret:
            ts, sig = sign_webhook_body(raw, self.secret)
            headers["X-OpenFlow-Timestamp"] = ts
            headers["X-OpenFlow-Signature"] = sig

        req = urllib.request.Request(url, data=raw if payload is not None else None, headers=headers, method=method.upper())
        try:
            with urllib.request.urlopen(req, timeout=self.timeout) as resp:
                body = resp.read().decode("utf-8", errors="replace")
                return {"ok": 200 <= resp.status < 300, "status": resp.status, "data": _safe_json(body), "raw": body}
        except urllib.error.HTTPError as exc:
            body = exc.read().decode("utf-8", errors="replace")
            return {"ok": False, "status": exc.code, "data": _safe_json(body), "raw": body, "error": f"HTTP {exc.code}"}
        except urllib.error.URLError as exc:
            return {"ok": False, "status": 0, "data": None, "raw": "", "error": str(exc.reason)}

    def redeem_pairing_code(self, plugin_id: str, code: str, device: str = "Python Client") -> dict[str, Any]:
        """Exchange a 60-second client pairing code (`ofp_*`) for a persistent PAT (`ofc_*`)."""
        return self.request("POST", f"/api/plugin/{plugin_id}/pair/redeem", {"code": code, "device": device})

    def ai_chat(
        self,
        plugin_id: str,
        messages: list[dict[str, Any]],
        *,
        model: str = "",
        temperature: float | None = None,
        max_tokens: int | None = None,
        json_mode: bool = False,
    ) -> dict[str, Any]:
        """Call OpenFlow's unified OpenAI-compatible AI Gateway (`/api/ai-proxy.php`)."""
        url = f"{self.base_url}/api/ai-proxy.php"
        payload: dict[str, Any] = {"messages": messages}
        if model:
            payload["model"] = model
        if temperature is not None:
            payload["temperature"] = temperature
        if max_tokens is not None:
            payload["max_tokens"] = max_tokens
        if json_mode:
            payload["response_format"] = {"type": "json_object"}
        raw = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        headers: dict[str, str] = {
            "Accept": "application/json",
            "Content-Type": "application/json; charset=utf-8",
            "X-OpenFlow-Plugin-Id": plugin_id,
            "X-OpenFlow-Tenant": self.tenant,
        }
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        req = urllib.request.Request(url, data=raw, headers=headers, method="POST")
        try:
            with urllib.request.urlopen(req, timeout=self.timeout) as resp:
                body = resp.read().decode("utf-8", errors="replace")
                return {"ok": 200 <= resp.status < 300, "status": resp.status, "data": _safe_json(body), "raw": body}
        except urllib.error.HTTPError as exc:
            body = exc.read().decode("utf-8", errors="replace")
            return {"ok": False, "status": exc.code, "data": _safe_json(body), "raw": body, "error": f"HTTP {exc.code}"}
        except urllib.error.URLError as exc:
            return {"ok": False, "status": 0, "data": None, "raw": "", "error": str(exc.reason)}


def verify_forward_auth_from_env(
    headers: Mapping[str, str],
    env: Mapping[str, str] | None = None,
    *,
    skew: int = 300,
    now: int | None = None,
) -> OpenFlowActor | None:
    """Verify OpenFlow ForwardAuth headers using `OF_GATEWAY_SECRET` / `OPENFLOW_BRIDGE_SECRET` (+ `*_PREV` rotation)."""
    src = os.environ if env is None else env
    secrets = [
        s.strip()
        for s in (
            src.get("OF_GATEWAY_SECRET") or "",
            src.get("OF_GATEWAY_SECRET_PREV") or "",
            src.get("OPENFLOW_BRIDGE_SECRET") or "",
            src.get("OPENFLOW_BRIDGE_SECRET_PREV") or "",
            src.get("OF_BRIDGE_SECRET") or "",
            src.get("OF_BRIDGE_SECRET_PREV") or "",
        )
        if s.strip()
    ]
    if not secrets:
        return None
    return verify_actor_headers(headers, secrets, skew=skew, now=now)


def resolve_ai_proxy_config(
    plugin_id: str,
    env: Mapping[str, str] | None = None,
    *,
    tenant: str = "",
) -> dict[str, Any] | None:
    """Resolve OpenFlow AI Proxy URL & headers from env (`OPENFLOW_AI_PROXY_URL` or `OPENFLOW_BASE_URL`)."""
    src = os.environ if env is None else env
    explicit = (src.get("OPENFLOW_AI_PROXY_URL") or "").strip()
    base = (src.get("OPENFLOW_BASE_URL") or "").strip().rstrip("/")
    url = explicit or (f"{base}/api/ai-proxy.php" if base else "")
    token = (
        src.get("OPENFLOW_AI_PROXY_TOKEN")
        or src.get("OPENFLOW_BRIDGE_SECRET")
        or src.get("OF_BRIDGE_SECRET")
        or ""
    ).strip()
    if not url or not token:
        return None
    eff_tenant = (tenant or src.get("OPENFLOW_TENANT") or "default").strip() or "default"
    return {
        "url": url,
        "token": token,
        "tenant": eff_tenant,
        "headers": {
            "Authorization": f"Bearer {token}",
            "X-OpenFlow-Plugin-Id": plugin_id,
            "X-OpenFlow-Tenant": eff_tenant,
        },
    }


def _safe_json(text: str) -> Any:
    try:
        return json.loads(text)
    except Exception:
        return None
