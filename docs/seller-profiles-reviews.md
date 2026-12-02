# Sotuvchi profili va tasdiqlangan xarid sharhlari

Barcha yo'llar `/api/v1` ostida. Sotuvchi identifikatori ikki mustaqil turga ega: `business/{id}` — biznes ID, `private/{id}` — shaxsiy sotuvchining foydalanuvchi IDsi. Bir shaxsning do'koni va shaxsiy e'lonlari aralashtirilmaydi; bir nechta do'konning reytinglari ham alohida.

| Usul | Yo'l | Vazifa |
| --- | --- | --- |
| GET | `/sellers/{kind}/{id}` | Ochiq profil va haqiqiy reyting statistikasi |
| GET | `/sellers/{kind}/{id}/listings` | Faqat shu sotuvchining chop etilgan e'lonlari |
| GET | `/sellers/{kind}/{id}/reviews` | Tasdiqlangan xarid sharhlari, yangisi birinchi |
| GET | `/me/sellers/{kind}/{id}/review-eligibility` | Token egasi sharh bera oladigan tugallangan buyurtmalar |
| POST | `/me/sellers/{kind}/{id}/reviews` | Tugallangan o'z xaridi asosida bitta sharh yaratish |

`kind` — `business` yoki `private`. `/me/` endpointlari Sanctum autentifikatsiyasini talab qiladi va javoblari `private, no-store` bilan qaytadi.

Profilning `data` obyekti: `id`, `kind`, `type` (`shop` / `private`), `business_type` (biznesning asl turi yoki `null`), `name`, `description`, `city`, `address`, `phone`, `branches`, `listing_count`, `review_count`, `rating_average`, `can_receive_reviews`. Sharh bo'lmasa o'rtacha reyting `null`, soni `0` bo'ladi.

Faqat `active` va o'chirilmagan biznes ochiq. Biznes manzili, telefoni va faol filiallarning `id`, `name`, `city`, `address`, `phone` maydonlari avvaldan ochiq biznes ma'lumotlaridir. Shaxsiy profilda telefon va ko'cha manzili doimo `null`; shahar ham hisobning yopiq profilidan emas, ochiq e'londan olinadi. Ochiq shaxsiy e'loni yo'q foydalanuvchi profili `404` qaytaradi. Email, ichki moderatsiya, xaridor manzili va buyurtma kontaktlari ommaga chiqmaydi.

E'lon va sharh ro'yxatlari `data`, `links`, `meta` bilan sahifalanadi. `page` kamida 1; `per_page` 1–50, standart 20. E'lonlarda ixtiyoriy `section=cars|parts|moto` va `exclude_listing_id` ham mavjud. Sharh ro'yxatiga `summary: {review_count, rating_average}` qo'shiladi.

Sharhning ochiq shakli:

```json
{
  "id": 12,
  "rating": 5,
  "comment": "Mahsulot tavsifga mos keldi.",
  "author_name": "Ali K.",
  "verified_purchase": true,
  "created_at": "2026-12-02T10:00:00+00:00"
}
```

Bu faqat format namunasi; migratsiya test sharhlari yoki reyting yaratmaydi. Muallifning ismi va familiya bosh harfi ko'rsatiladi, xaridor IDsi va buyurtma IDsi ommaga chiqarilmaydi.

Eligibility javobi: `data: {can_review, reason, orders}`. `orders` — joriy xaridorning aynan shu do'kondagi eng yangi 30 ta sharh berilmagan, `completed` holatdagi buyurtmasi; har birida faqat `id`, `created_at`, `titles` bor. `reason`: ruxsat bo'lsa `null`, aks holda `private_seller`, `own_shop`, `verified_purchase_required` yoki `already_reviewed`.

Sharh yuborish:

```json
{"order_id": 42, "rating": 5, "comment": "Mahsulot tavsifga mos keldi."}
```

`rating` — butun 1–5, `comment` — bo'sh bo'lmagan matn, ko'pi bilan 2000 belgi. Buyurtmaning xaridori token egasi, biznesi URLdagi do'kon, holati `completed` bo'lishi shart. Sotuvchi yoki do'kon xodimi o'z do'koniga sharh yozolmaydi. Har buyurtmaga bitta sharh DB unique cheklovi va tranzaksiyadagi qulf bilan himoyalanadi; takroriy yuborish `409`, boshqa xaridor buyurtmasi `403`, tugallanmagan yoki boshqa do'kon xaridi `422` beradi.

Isbot buyurtma va uning saqlangan mahsulot nusxasiga bog'liq: e'lon keyinchalik yashirilsa yoki yumshoq o'chirilsa ham tugallangan xarid sharhi saqlanadi. Hozir shaxsiy avtomobil savdosi uchun platformada tasdiqlangan yakuniy tranzaksiya yo'q; shuning uchun bunday profillarga sun'iy tasdiqlangan sharh berilmaydi.

Mobil mijoz yuborishdan so'ng profil, sharhlar va eligibility ma'lumotlarini qayta yuklashi kerak; yuborish javobi `201` va `data` ichida yangi sharhni qaytaradi. Network xatosidan keyingi takror `409` bo'lsa, eligibility/sharhlarni yangilang; yangi sharh yaratilganini taxmin qilmang.
