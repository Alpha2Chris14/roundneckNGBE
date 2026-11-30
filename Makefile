.PHONY: test lint audit fresh queue schedule k6
test:      ; php artisan test
lint:      ; vendor/bin/phpstan analyse --memory-limit=1G
audit:     ; composer audit
fresh:     ; php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder
queue:     ; php artisan queue:work --tries=3 --backoff=10
schedule:  ; php artisan schedule:work
k6:        ; k6 run loadtest/catalog-and-checkout.js
