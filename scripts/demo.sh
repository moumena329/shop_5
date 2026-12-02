#!/usr/bin/env bash
set -uo pipefail
BASE="${BASE:-http://localhost:8000/api/v1}"

login() { curl -s -X POST "$BASE/auth/login" -H 'Content-Type: application/json' \
  -d "{\"email\":\"$1\",\"password\":\"$2\"}" | jq -r '.data.access_token'; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
hr() { printf '\n=== %s ===\n' "$1"; }

ADMIN=$(login admin@example.com 'Admin@12345')
C1=$(login customer1@example.com 'Customer@123')
C2=$(login customer2@example.com 'Customer@123')
auth() { echo "Authorization: Bearer $1"; }

security() {
  hr "1) بلا رمز => 401"
  curl -s "$BASE/orders" | jq -c .
  hr "2) زبون 1 ينشئ طلباً"
  ORDER=$(curl -s -X POST "$BASE/orders" -H "$(auth "$C1")" -H 'Content-Type: application/json' \
    -d '{"items":[{"product_id":2,"quantity":1}]}' | jq -r '.data.id'); echo "order id = $ORDER"
  hr "3) زبون 2 يحاول فتح طلب زبون 1 بتغيير الرقم => 403"
  curl -s "$BASE/orders/$ORDER" -H "$(auth "$C2")" | jq -c .
  hr "4) زبون 1 يحاول تغيير حالة طلبه => 403"
  curl -s -X PATCH "$BASE/orders/$ORDER/status" -H "$(auth "$C1")" -H 'Content-Type: application/json' -d '{"status":"confirmed"}' | jq -c .
  hr "5) المسؤول يغيّر الحالة => 200"
  curl -s -X PATCH "$BASE/orders/$ORDER/status" -H "$(auth "$ADMIN")" -H 'Content-Type: application/json' -d '{"status":"confirmed"}' | jq -c '.data.status'
  hr "6) ترويسات الأمان"
  curl -sI "$BASE/products" | grep -iE 'x-content-type|x-frame|content-security|referrer|strict-transport|cache-control'
  hr "7) تحديد محاولات الدخول: 7 محاولات خاطئة (يُتوقع 401 ثم 429)"
  for i in $(seq 1 7); do code -X POST "$BASE/auth/login" -H 'Content-Type: application/json' -d '{"email":"x@x.com","password":"wrong-pass"}'; echo -n ' '; done; echo
}

race() {
  hr "Race Condition: منتج 4 بقطعة واحدة، 20 طلباً متزامناً"
  curl -s -X PUT "$BASE/products/4/stock" -H "$(auth "$ADMIN")" -H 'Content-Type: application/json' -d '{"quantity":1}' | jq -c .
  seq 1 20 | xargs -P 20 -I{} curl -s -o /dev/null -w '%{http_code}\n' -X POST "$BASE/orders" \
    -H "$(auth "$C1")" -H 'Content-Type: application/json' -d '{"items":[{"product_id":4,"quantity":1}]}' | sort | uniq -c
  echo "(المتوقع: سطر واحد 201 والباقي 409)"
  curl -s "$BASE/products/4" | jq -c '.data.stock'
}

outage() {
  hr "المستودع متوقف: أوقفه أولاً بـ  docker compose stop warehouse"
  echo "عرض منتج (يظهر بلا كمية مع توضيح):"; curl -s "$BASE/products/1" | jq -c '.data.stock'
  echo "إنشاء طلب:"; curl -s -w '\nHTTP %{http_code}\n' -X POST "$BASE/orders" -H "$(auth "$C1")" -H 'Content-Type: application/json' \
    -d '{"items":[{"product_id":1,"quantity":1}]}'
  echo "لإظهار المهلة: ARTIFICIAL_DELAY_MS=5000 docker compose up -d warehouse  ثم أعد الطلب => 504"
}

case "${1:-all}" in
  security) security ;; race) race ;; outage) outage ;;
  all) security; race ;;
esac
