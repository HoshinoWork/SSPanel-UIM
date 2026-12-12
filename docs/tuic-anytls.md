# SSPanel-UIM 26.3.0 的 TUIC v5 和 AnyTLS 节点

后台创建节点时选择 **TUIC** 或 **AnyTLS**。TUIC 继续使用已有的 `sort=2`，AnyTLS 使用 `sort=16`。面板的 sing-box 和 Mihomo 订阅会带上协议所需的凭据。

两种节点共用以下 `custom_config` 格式。

```json
{
  "offset_port_node": 8443,
  "offset_port_user": 8443,
  "host": "proxy.example.com",
  "allow_insecure": false
}
```

- `offset_port_node` 为节点实际监听端口，默认 443。
- `offset_port_user` 为订阅发布端口，省略时沿用监听端口。使用端口映射时填写外部端口。
- `host` 为客户端校验证书的 TLS 名称，留空时使用节点地址。证书和私钥路径填写在节点服务器本地。
- `allow_insecure` 默认关闭。它只控制订阅客户端的证书校验。
- TUIC 另支持 `congestion_control`，可选 `bbr`、`cubic` 或 `new_reno`，默认 `bbr`。

TUIC 节点监听 UDP，客户端使用用户的 UUID 和节点密码。AnyTLS 节点监听 TCP，客户端使用用户的节点密码。使用 XrayR 工作树下 `singbox/` 的节点后端来对接。HY2 继续使用原有的节点后端和协议配置。

对接沿用面板的 `webAPIUrl`、`muKey` 和 `mod_mu` 路由。节点的 `APIHost` 填面板配置的 HTTPS 地址。部署面板后执行 `php xcat Migration latest`，应用迁移 `2026091300-add_xrayr_traffic_reports`。该表用于在节点补报时按节点 ID 和 `report_id` 去重。

本地可运行 `php tests/Standalone/tls-proxy.php` 检查凭据、订阅、在线 IP、流量幂等和节点状态。

## 权限和用量

- 普通用户需未封禁、未过期，且满足节点等级与分组要求。用尽配额后，关闭 `keep_connect` 会撤销权限，开启时降至 1 Mbps。
- 管理员沿用面板的节点访问特权，账号封禁、过期、等级、分组和个人流量耗尽均不阻断节点访问。显式限速、在线 IP 数、凭据校验、节点开关和节点带宽上限仍然生效。管理员流量照常入账。
- 使用 `singbox-proxy-v1` 上报时，每批必须提供 `report_id`，每个用户只能有一条记录。上下行分别乘以倍率并四舍五入到字节，今日用量按两者之和增加。节点用量、用户累计原始用量和小时记录不乘倍率。
- 面板返回 502 或 503 时，运行中的节点沿用最近一次成功同步的配置和用户权限。可用的接口仍会独立更新。恢复后按原批次补报，动态倍率和小时记录按面板首次成功入账时间计算。故障期间可能超出配额，权限变更也可能延迟生效。
