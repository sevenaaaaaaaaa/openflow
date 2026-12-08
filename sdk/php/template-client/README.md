# Hello Client Connector（Platform v3 桌面/浏览器连接器模板）

面向桌面软件（Electron / Tauri / Swift / Python CLI）或浏览器扩展的连接器服务端模板：
- 60 秒一次性配对码签发（`FamilyBridge::issuePairingCode`）与深链协议支持
- 原子核销防重放兑换持久 PAT Token（`FamilyBridge::redeemPairingCode`）
- 按最小 Scope 鉴权入站同步（`FamilyBridge::verifyClientToken`）并触发 `EventBus::publish`

## 快速生成

```bash
php bin/of plugin new my-connector --runtime=client --area=studio
php bin/of plugin validate plugins/my-connector
```
