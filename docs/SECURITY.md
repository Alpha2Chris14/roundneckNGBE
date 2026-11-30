# Security notes

| Risk | Control | Verified by test |
|---|---|---|
| Forged payment confirmation | HMAC-SHA512 signature check on the **raw body**, re-verify with Paystack, amount + currency check, idempotent event store | `PaymentTest::test_forged_or_unsigned_webhook...`, `test_replayed_webhook...`, `test_amount_mismatch...`, `test_redirect_callback_alone...` |
| Price tampering | Prices never accepted from client; server recomputes, re-resolves shipping rate | `CheckoutTest::test_client_cannot_tamper_with_prices`, `ShippingTest::test_customer_cannot_pick_a_rate...` |
| Overselling / race | Atomic conditional UPDATE reservation, expiry job, ledger | `CheckoutTest::test_last_item_cannot_be_sold_twice` |
| Broken access control (admin) | `auth:sanctum` + `staff` + `permission:` on every admin route, checked before model binding; protected Owner role | `PermissionTest::test_every_admin_route_denies_staff_without_permissions` |
| IDOR on orders/addresses/chats | Owner-or-secret-token resolution, 404 for everything else; unguessable tokens | `CheckoutTest::test_customer_cannot_read_another_customers_order`, `SecurityTest::test_object_level_access_on_addresses` |
| Privilege escalation | `type/status/google_id` not mass-assignable; only Owner can grant Owner; last Owner protected | `AuthTest::test_cannot_self_promote...`, `PermissionTest::test_staff_manager_cannot_grant_owner_role` |
| Brute force / enumeration | Per-email+IP throttle, 5-strike lockout, identical error for unknown user, generic forgot-password reply | `AuthTest::test_wrong_password...`, `test_login_endpoint_is_rate_limited`, `test_forgot_password_never_reveals...` |
| SQL injection | Eloquent bindings only; LIKE input escaped; sort/filter values whitelisted | `SecurityTest::test_search_input_is_treated_as_data_not_sql` |
| XSS | HTMLPurifier on all admin rich text; invoice HTML escaped; CSP `default-src 'none'` on API | `SecurityTest::test_rich_text_is_sanitised_against_xss` |
| Malicious uploads | Content-type sniffing (`mimes`), size/dimension limits, SVG rejected, random file names, proofs on a **private** disk streamed only to authorised staff | `CatalogTest::test_image_upload_rejects_svg...`, `PaymentTest::test_proof_files_are_only_served...` |
| Secrets in code/logs | Env/secret manager, encrypted bank numbers + 2FA secrets, log redaction processor, gitleaks in CI | `RedactProcessorTest` |
| Tampering with history | Append-only audit log (model blocks update/delete); orders keep snapshots | `SecurityTest::test_audit_log_is_append_only` |
| CSV formula injection | Exported cells starting with `= + - @` are neutralised | (manual) |
| Session theft | Staff tokens 12h, customer 30d, revocable sessions, password reset signs out everywhere | `SecurityTest::test_password_reset_signs_out_other_devices` |

## Before go-live (not automated here)
1. External penetration test; fix every critical/high finding. 2. Run the OWASP ZAP job in CI against staging. 3. Rotate every key that ever touched a dev machine.
4. Confirm webhook secret + URL in Paystack, restrict the webhook route to Paystack IPs at the proxy if you can. 5. Enforce 2FA for all staff (the Owner at minimum).
6. Review `config/cors.php` origins and `TRUSTED_PROXIES`. 7. Run a restore drill from backup.
