# 智简魔方 V10 · 零零陆康乐虚拟主机 1.0.0

在智简魔方 V10 销售康乐虚拟主机，订单付款后按套餐自动开通。客户可在会员中心查看解析 IP 和已绑定域名，一键登录 EasyPanel、启停空间、重置密码和续费。域名绑定与解绑在 EasyPanel 操作，自动续费开关需站点启用相应功能。

适用于智简魔方业务系统 V10 10.7.5 全新安装，需自备 Kangle 和已配置有效 HTTPS 证书的 EasyPanel。已有 kanglehost 模块、接口或历史数据的站点请勿覆盖、降级或并装。

**[智简魔方应用市场（审核通过后可用，标识待核）](https://my.idcsmart.com/shop/shop_detail.html?id=2819)** · [GitHub 安装包 1.0.0](https://github.com/006IDC/zjmf-v10-kanglehost/releases/download/v1.0.0-r2/kanglehost-1.0.0.zip) · [提交问题](https://github.com/006IDC/zjmf-v10-kanglehost/issues/new) · [零零陆云计算](https://www.006idc.cn/)

> 请先使用上方 GitHub 安装包。市场详情中的模块标识尚待核实，请勿安装标识与 Kanglehost 不符的包。

本次安全修订为 1.0.0-r2，模块版本仍为 1.0.0。请停用旧的 HTTP 面板地址，改用 HTTPS 后测试连接。若曾通过 HTTP 传输密码，请在确认连接安全后更换相关密码。

## 安装与配置

1. 备份站点和数据库。核对系统中没有同名模块、关联商品或旧表。曾安装过该模块的站点，请保留原版本并先确认数据迁移方案。
2. 从发行页下载 kanglehost-1.0.0.zip，按[校验文件](SHA256SUMS.txt)核对 SHA-256。解压至站点 public/plugins/ 目录，确认主文件位于 public/plugins/server/kanglehost/Kanglehost.php。不要把 GitHub 的源码归档当作安装包。
3. 在 V10 后台的接口管理中选择康乐虚拟主机，配置 EasyPanel 接口地址与安全码。仅支持证书有效且主机名匹配的 HTTPS 地址。未填写协议时默认使用 HTTPS，显式 HTTP 地址会被拒绝。首次创建接口时模块会初始化数据表，若出现结构提示，请先检查数据库权限和表结构。
4. 测试连接后，将测试商品关联到该接口，设置网页空间、数据库空间、流量、域名额度、带宽等套餐参数和价格。用测试客户下单，核对开通的空间、状态及到期日，再开放销售。

## 使用与排查

客户可在产品详情进入面板。绑定域名后需要另行配置 DNS，域名列表只反映面板绑定结果。自动续费是否实际扣款取决于站点设置、定时任务及余额。

开通或复制商品失败时，请先核对面板中的账号和商品配置，避免重复创建。已产生业务数据时，请勿直接卸载、删除数据表或覆盖旧版。反馈问题时请提供系统版本、模块版本、复现步骤及脱敏后的提示。

本模块自研代码按 [MIT 许可](LICENSE) 开源。本模块不包含智简魔方、Kangle 或 EasyPanel 软件及其使用许可。

## 本地验证

在仓库根目录执行 python3 tools/verify.py，检查 PHP 语法、文件清单、静态资源和模拟首次安装。运行 python3 tools/verify.py dist 会另行生成两个 ZIP，输出目录中不能有同名文件。kanglehost-1.0.0.zip 用于手动安装，kanglehost.zip 仅用于提交应用市场。首次安装测试使用内存数据，不会连接真实面板。
