# Changelog

## 1.0.0 — 2026-12-18

First release, tested against the vectors computed by CMI's reference PHP scripts.

- **Standard kit**: signed payment requests (`ver3`, SHA-512), the auto-posting payment page, callback
  verification and answers (`ACTION=POSTAUTH`, `APPROVED`, `FAILURE`), billing-field cleaning as in CMI's PHP.
- **API kit**: PostAuth, Credit (refund), Void, ORDERSTATUS and ORDERHISTORY over CMI's XML API, with a cURL
  transport (https only, no redirects, 1 MB answer cap) and a hardened XML reader.
- **Laravel**: `config/cmi.php`, the `CMI` facade, the `cmi.callback`, `cmi.return.ok` and `cmi.return.fail`
  routes, the `PaymentSucceeded`, `PaymentFailed` and `CustomerReturned` events, `ValidatesOrder`, and the
  `cmi:check`, `cmi:status` and `cmi:history` commands.
- **Testing**: `CMI::fakeApi()` / `FakeCmiApi`.
- **Custom callback answers**: `callback_responses` in `config/cmi.php` (`CMI_SUCCESS_RESPONSE`,
  `CMI_DECLINED_RESPONSE`, `CMI_FAILURE_RESPONSE`).
- **Security (pre-publication audit)**:
  - the URLs signed for CMI (`callbackUrl`, `okUrl`, `failUrl`, `shopUrl`) are built from `APP_URL`, never
    from the request's `Host` header, and the callback URL must be https in production;
  - the order check records the payment before CMI is answered, and may return `OrderCheck::AlreadyPaid` for
    a payment it recorded before: CMI gets the same answer and `PaymentSucceeded` is not sent again;
  - post-answer events run once per callback, even in an application that serves several requests.
- Requires PHP 8.2+ and Laravel 12 or 13.
