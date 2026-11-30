# Example flows (curl)

Set `API=http://localhost:8000/api/v1`. Responses are JSON. Money is in **minor units** (150000 = 1,500.00 NGN).

## A. Owner: create a product with variants
```bash
TOKEN=$(curl -s $API/auth/login -H 'Content-Type: application/json' -d '{"email":"owner@yourshop.com","password":"..."}' | jq -r .token)
H=(-H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json')

# 1) preview the combinations + suggested SKUs
curl -s $API/admin/products/generate-variants "${H[@]}" -d '{"sku_prefix":"TEE","options":[{"name":"Size","values":["S","M","L"]},{"name":"Color","values":["Black","White"]}]}'

# 2) create it (each variant: own SKU, price override, sale price, stock)
curl -s $API/admin/products "${H[@]}" -d '{
  "name":"Classic Tee","status":"active","currency":"NGN","base_price":850000,"sale_price":700000,"is_featured":true,
  "category_ids":[1],"meta_title":"Classic Cotton Tee","weight_grams":220,
  "options":[{"name":"Size","values":["S","M","L"]},{"name":"Color","values":[{"value":"Black","swatch":"#111"},{"value":"White","swatch":"#fff"}]}],
  "variants":[
    {"sku":"TEE-S-BLACK","option_values":{"Size":"S","Color":"Black"},"stock":20},
    {"sku":"TEE-L-WHITE","option_values":{"Size":"L","Color":"White"},"stock":5,"price":900000}
    /* ...one entry per combination you sell */
  ]}'

# 3) images (multipart), optionally tied to a variant
curl -s $API/admin/products/1/images -H "Authorization: Bearer $TOKEN" -F 'images[]=@front.jpg' -F 'variant_id=2'
```

## B. Admin: dedicated bank account + a custom role
```bash
curl -s $API/admin/bank-accounts "${H[@]}" -d '{"bank_name":"GTBank","account_name":"My Shop Ltd","account_number":"0123456789","currency":"NGN"}'
curl -s $API/admin/roles "${H[@]}" -d '{"name":"Warehouse","permissions":["orders.view","orders.update_status","shipping.fulfill","inventory.view"]}'
curl -s $API/admin/staff/invite "${H[@]}" -d '{"email":"sam@yourshop.com","name":"Sam","role_ids":[7]}'
```

## C. Customer (guest) pays with Paystack
```bash
# add to cart; the cart token comes back in the X-Cart-Token header and in data.token
curl -si $API/cart/items -H 'Content-Type: application/json' -d '{"variant_id":2,"quantity":1}'
CART=c_xxxxxxxx
G=(-H "X-Cart-Token: $CART" -H 'Content-Type: application/json')

curl -s $API/cart/coupon "${G[@]}" -d '{"code":"SAVE10"}'
curl -s $API/checkout/shipping-rates "${G[@]}" -d '{"shipping_address":{"first_name":"Ada","last_name":"O","line1":"1 Marina","city":"Lagos","country":"NG","postal_code":"100001"}}'
curl -s $API/checkout/payment-methods?country=NG "${G[@]}"
curl -s $API/checkout "${G[@]}" -d '{"email":"ada@example.com","payment_method":"paystack","shipping_rate_id":"zone:1",
  "shipping_address":{"first_name":"Ada","last_name":"O","line1":"1 Marina","city":"Lagos","country":"NG","postal_code":"100001"}}'
# -> data.payment.authorization_url: send the customer there. Order flips to paid only via the Paystack webhook.
```
Point Paystack's dashboard webhook at `https://YOUR-API/api/v1/webhooks/paystack`.

## D. Customer pays by bank transfer, admin confirms
```bash
# checkout with "payment_method":"bank_transfer" -> data.payment has bank name/account/reference, data.order_token is the guest's secret
curl -s $API/orders/SO-261130-ABCDE/payment-proof -F token=ORDER_TOKEN -F proof=@receipt.jpg -F sender_name="Ada O" -F amount=8500.00

# admin side
curl -s $API/admin/payments/pending-transfers "${H[@]}"
curl -s -X POST $API/admin/payments/12/approve "${H[@]}" -d '{}'                       # full amount
curl -s -X POST $API/admin/payments/12/approve "${H[@]}" -d '{"received_amount":500000}' # partial: order stays pending
curl -s -X POST $API/admin/payments/12/reject  "${H[@]}" -d '{"reason":"Amount does not match"}'
```

## E. Fulfil and track
```bash
curl -s $API/admin/orders/5/shipments "${H[@]}" -d '{"items":[{"order_item_id":9,"quantity":1}],"carrier":"DHL","tracking_number":"123","tracking_url":"https://..."}'
curl -s -X PATCH $API/admin/shipments/3 "${H[@]}" -d '{"status":"delivered"}'
curl -s "$API/track-order?number=SO-261130-ABCDE&email=ada@example.com"     # guest tracking
```

## F. Guest creates an account afterwards
```bash
curl -s $API/orders/SO-261130-ABCDE/create-account -H 'Content-Type: application/json' -d '{"token":"ORDER_TOKEN","password":"...","password_confirmation":"..."}'
# after the email is verified, all past orders with that email attach to the account
```

## G. Storefront tracking events (analytics)
```bash
curl -s $API/t -H 'Content-Type: application/json' -d '{"session_id":"abc123def456","type":"page_view","path":"/","utm_source":"instagram","utm_campaign":"launch"}'
```
Types: `page_view, product_view, add_to_cart, remove_from_cart, checkout_start, payment_submitted, search`. `purchase` is recorded by the server. Honours `DNT`, `Sec-GPC` and `X-Consent: denied`.

## H. Headers the storefront should send
`X-Cart-Token` (guest cart), `X-Currency` (display/cart currency), `X-Session-Id` (links orders to traffic sources), `X-Source` (optional channel).
