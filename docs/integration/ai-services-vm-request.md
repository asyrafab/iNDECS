# Permohonan pelayan perkhidmatan AI (MBSP AI Ecosystem)

Tarikh: 6 Disember 2026. Rujukan: [ADR-449](../adr/ADR-449-ai-services-server-and-interim-cloud.md).
Kepada: Bahagian Teknologi Maklumat. Daripada: Pasukan program iNDECS.

## Tujuan

iNDECS dijadualkan beroperasi pada Januari 2027. Pembantu AMIRA dan get laluan AI (AI gateway) perlu
dipasang pada pelayan berasingan, bukan pada pelayan iNDECS. Pelayan ini tidak menjalankan model AI
dan tidak memerlukan GPU. Ia hanya memajukan permintaan kepada penyedia model.

## Pelayan yang dipohon

| Nama hos | Kegunaan | OS | CPU | RAM | Cakera |
|---|---|---|---|---|---|
| `ai.mbsp.gov.my` | Produksi | Ubuntu 24.04 LTS | 4 | 8 GB | 100 GB |
| `ai-st.mbsp.gov.my` | Staging | Ubuntu 24.04 LTS | 2 | 4 GB | 60 GB |

Kedua-duanya berada dalam rangkaian dalaman yang sama dengan `indecs.mbsp.gov.my` (10.10.1.65) dan
`indecs-st.mbsp.gov.my` (10.10.1.70).

## Rangkaian dan keselamatan

| Dari | Ke | Port | Catatan |
|---|---|---|---|
| `indecs` 10.10.1.65 | `ai` | TCP 443 | HTTPS dalaman |
| `indecs-st` 10.10.1.70 | `ai-st` | TCP 443 | HTTPS dalaman |
| `ai`, `ai-st` | Penyedia model awan (domain akan dimaklumkan) | TCP 443 keluar | Hanya domain penyedia; tiada akses Internet lain |
| Pentadbir | `ai`, `ai-st` | TCP 22 | SSH dengan kunci sahaja |

- Rekod DNS dalaman untuk kedua-dua nama hos.
- Sijil TLS dalaman (CA MBSP) untuk `ai.mbsp.gov.my` dan `ai-st.mbsp.gov.my`.
- Tiada port lain dibuka kepada pengguna. Get laluan AI hanya mendengar pada `127.0.0.1`.

## Soalan kepada BTM

1. Adakah trafik keluar ke Internet melalui peraturan firewall terus, atau melalui proksi? Jika proksi,
   adakah ia memeriksa TLS (memerlukan sijil CA MBSP pada pelayan)?
2. Bolehkah peraturan firewall ditetapkan mengikut nama domain (FQDN)? Alamat IP penyedia awan berubah.
3. Siapa mengeluarkan sijil TLS dalaman dan mencipta rekod DNS?
4. Bolehkah pasukan program diberi akses SSH (kunci sahaja) dan sudo untuk perkhidmatan sendiri?
   Adakah Docker dibenarkan pada pelayan MBSP?
5. Bolehkah pangkalan data PostgreSQL kecil pada `ai` dimasukkan dalam sandaran harian?

## Data

Pelayan ini tidak menyimpan rekod pemohon. Log hanya mengandungi metadata permintaan (masa, jumlah
token, status), disimpan 90 hari. Kunci penyedia disimpan dalam fail persekitaran yang dilindungi
pada pelayan sahaja.

## Fasa seterusnya

Apabila pelayan GPU MBSP tersedia (dijangka tidak lebih awal daripada Julai 2027), laluan keluar ke
awan akan ditutup dan get laluan dihalakan ke pelayan GPU dalam rangkaian dalaman.
