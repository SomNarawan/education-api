# Education API

REST API backend สำหรับระบบฐานข้อมูลนิสิต พัฒนาด้วย Laravel 12 และใช้งานคู่กับ frontend `education-web` ระบบดูแลข้อมูลนิสิต อาจารย์ที่ปรึกษา ข้อมูลอ้างอิง การนำเข้าไฟล์ Excel และข้อมูลผลการเรียน พร้อมเชื่อมต่อ CMIS และ Personnel API ของมหาวิทยาลัย

## ภาพรวมระบบ

ข้อมูลของระบบแบ่งเป็น 3 แหล่งหลัก:

| แหล่งข้อมูล | ข้อมูลที่รับผิดชอบ |
|---|---|
| MySQL (`education_dss`) | นิสิต อาจารย์ที่ปรึกษา ข้อมูลผู้ปกครอง master data ประวัตินำเข้า และประวัติ sync |
| Local storage (`storage/app/private`) | แผนการเรียน ผลการเรียน สรุปกราฟ ไฟล์นำเข้า และไฟล์ผลลัพธ์ |
| External APIs | หลักสูตร/แผนการเรียน/บุคลากรจาก CMIS และคณะ/ภาควิชาจาก Personnel API |

```mermaid
flowchart LR
    Client[education-web / API client] --> Auth{Authentication}
    Auth -->|Bearer JWT| API[Laravel API]
    Auth -->|X-API-KEY| Portal[Portal Main API]
    Auth -->|Public| Health[Health / Portal Login / Mock Login]
    Health -.->|get-role, exchange-token, verify.php| ENGMain[ENG Main / KU All Login]
    API --> DB[(MySQL education_dss)]
    API --> Storage[(Local JSON / Excel)]
    API --> CMIS[CMIS API]
    API --> Personnel[Personnel API]
    Portal --> DB
    Health --> DB
    Health --> Storage
    Health --> CMIS
    Health --> Personnel
```

ประเด็นสำคัญของสถาปัตยกรรม:

- โครงสร้างทุกตารางอยู่ใน `database/migrations` และข้อมูลตั้งต้น (จังหวัด/อำเภอ/ตำบล, master data) อยู่ใน `database/seeders`
- Staff เข้าสู่ระบบด้วย KU All Login ผ่าน ENG Main แล้ว API นี้ออก JWT ของตัวเอง (HMAC) และตรวจสอบด้วย middleware ที่เขียนเอง token ของ portal เก็บเข้ารหัสไว้ฝั่ง server เท่านั้น
- ข้อมูลเกรดและแผนการเรียนถูกสร้างเป็น JSON แยกรายนิสิต ไม่ได้เก็บรายละเอียดรายวิชาทั้งหมดในฐานข้อมูล
- การสร้างหรือเปลี่ยนแผนการเรียนของนิสิตจะดึงข้อมูลจาก CMIS บันทึก snapshot และคำนวณไฟล์ผลการเรียนใหม่

## ความสามารถหลัก

### ข้อมูลนิสิต

- ค้นหาและกรองนิสิตตามอาจารย์ที่ปรึกษา ภาควิชา คณะ สถานะ ชื่อ และบันทึก
- เพิ่ม แก้ไข และ soft delete นิสิต พร้อมเก็บประวัติเมื่อเบอร์โทรผู้ปกครองเปลี่ยน
- มอบหมายหรือถอดอาจารย์ที่ปรึกษาหลายคนพร้อมกันแบบ transaction
- นำเข้านิสิตจาก Excel และดาวน์โหลดไฟล์ผลลัพธ์ของการนำเข้า
- จัดการบันทึกของนิสิตและประเภทบันทึก
- ดูภาพรวมผลการเรียนและรายวิชาที่ยังไม่เคยลงทะเบียน

### แผนการเรียนและผลการเรียน

- เก็บรายวิชาและโครงสร้างหลักสูตรจาก CMIS ร่วมกันตาม `study_plan_id` ใน `data/study_plans/{studyPlanId}/` และใช้ไฟล์เดิมเมื่อสร้างนิสิตในแผนที่มีข้อมูลแล้ว
- เมื่อประมวลผลการนำเข้าเกรด ระบบจะดึงรายวิชาและโครงสร้างหลักสูตรใหม่จาก CMIS ครั้งเดียวต่อแผนในรอบนั้น แล้วอัปเดตไฟล์กลางก่อนคำนวณผลการเรียน หากดึงข้อมูลไม่สำเร็จ แถวของแผนนั้นจะถูกรายงานว่านำเข้าไม่สำเร็จ
- เมื่อสร้างนิสิต ระบบจะสร้าง `data/enrollments/{studentId}.json` จากแผนการเรียนทันที แม้ยังไม่มีผลการเรียน
- นำเข้าเกรดจาก Excel ผ่าน queue และสร้างไฟล์ JSON สำหรับการลงทะเบียน วิชาที่ผ่าน/ไม่ผ่าน/เกินแผน และกราฟสรุป
- เก็บ `source_import_id` ระดับไฟล์ใน `data/grade_attempts/{studentId}.json` เพื่ออ้างถึงงานนำเข้าล่าสุด
- ไฟล์ JSON รายนิสิตทุกไฟล์ใน `data/` ตั้งชื่อตาม `students.id` ไม่ใช่รหัสนิสิต จึงแก้รหัสนิสิตได้โดยข้อมูลเกรดไม่หลุด ไฟล์นำเข้าเกรดยังใช้รหัสนิสิตเพื่อหานิสิตเหมือนเดิม
- server ที่ยังมีไฟล์ชื่อตามรหัสนิสิตแบบเดิม ให้ backup โฟลเดอร์ `data/` ก่อน แล้วรัน `php artisan students:migrate-json-files --dry-run` เพื่อดูรายการ จากนั้นรันโดยไม่ใส่ `--dry-run` ไฟล์ที่ไม่ตรงกับนิสิตคนใด (orphan) จะถูกแสดงไว้เฉยๆ ถ้าต้องการลบให้เพิ่ม `--prune-orphans`
- ล้างผลการเรียนผ่าน `DELETE /api/students/{id}/grades` ได้ 3 แบบตาม `scope`:
  - `all`: ทั้งหมด ลบไฟล์ผลการเรียนของนิสิตและตั้ง GPA/หน่วยกิตเป็น 0
  - `semester` (`study_year`, `semester`): หนึ่งภาคการศึกษา เฉพาะภาคก่อนหน้าภาคปัจจุบัน
  - `course` (`course_code`, `academic_year` เป็น ค.ศ., `semester`): วิชาเดียวในภาคเดียว รวมภาคปัจจุบัน ใช้เมื่อนำเข้าเกรดของวิชาที่นิสิตไม่ได้เรียน เพราะการนำเข้าซ้ำเพิ่มหรือเขียนทับเท่านั้น ไม่ลบวิชาที่หายไปจากไฟล์
- การล้างแบบ `semester` และ `course` ดึงแผนการเรียนล่าสุดจาก CMIS ก่อน ถ้าดึงไม่ได้จะใช้แผนที่เก็บไว้ใน `data/study_plans` (ไม่มีทั้งสองอย่าง หรือนิสิตยังไม่มีแผน ตอบ `409` พร้อมสาเหตุและไม่ลบอะไร) แล้วสร้างไฟล์ JSON และคำนวณ GPA/หน่วยกิตใหม่จากเกรดที่เหลือ

### Master data และระบบภายนอก

- CRUD ข้อมูลคำนำหน้าชื่อ ช่องทางรับเข้า โรงเรียนเดิม ความสัมพันธ์ผู้ปกครอง สถานะนิสิต ประเภทบันทึก และประเภทนำเข้า
- ให้บริการ list-of-values สำหรับฟอร์ม รวมถึงหลักสูตร แผนการเรียน บุคลากรหลักสูตร และนิสิตที่กำลังศึกษา
- Sync คณะและภาควิชาจาก Personnel API พร้อมบันทึกจำนวนรายการที่เพิ่ม แก้ไข ปิดใช้งาน และข้าม
- ให้บริการ Portal Main แบบ server-to-server ด้วย API key แยกจาก JWT

## เทคโนโลยี

| ส่วน | เทคโนโลยี |
|---|---|
| Backend | PHP ^8.2, Laravel 12 |
| Database / ORM | MySQL 8 หรือ MariaDB, Eloquent |
| Authentication | HMAC JWT: HS256, HS384 หรือ HS512 |
| Excel | SimpleXLSX, SimpleXLSXGen |
| Queue | Laravel Queue (`sync` หรือ `database`) |
| Asset build | Vite 7, Tailwind CSS 4 |
| Testing / style | PHPUnit 11, Laravel Pint |
| External services | CMIS API, Personnel API |

การยืนยันตัวตนใช้ `AuthenticateJwt` ที่เขียนเอง (ไม่มี Sanctum และไม่มีตาราง `users`)

## Requirements

- PHP >= 8.2 พร้อม extensions ที่ Laravel และ MySQL ต้องใช้ เช่น `pdo_mysql`, `mbstring`, `openssl`, `xml`, `ctype`, `json` และ `bcmath`
- Composer 2.x
- Node.js และ npm เมื่อต้องใช้ Vite หรือแก้ asset ของ Laravel
- MySQL 8.x หรือ MariaDB พร้อม schema `education_dss`
- URL/credential สำหรับ CMIS, Personnel API และ JWT secret จากทีมที่ดูแลระบบ

## การติดตั้งแบบ local

> `.env.example` ยังใช้ค่าเริ่มต้นแบบ Laravel skeleton (`sqlite`, database queue) จึงต้องแก้ค่าให้ตรงกับ environment ก่อนเปิดระบบ

```bash
git clone <repo-url> education-api
cd education-api
composer install
cp .env.example .env
php artisan key:generate
npm install
```

บน PowerShell ใช้ `Copy-Item .env.example .env` แทนคำสั่ง `cp`

ค่าขั้นต่ำที่ควรตรวจใน `.env`:

```env
APP_NAME="Education API"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=education_dss
DB_USERNAME=root
DB_PASSWORD=

# ใช้ file/sync ได้โดยไม่ต้องพึ่งตารางระบบของ Laravel
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync

JWT_SECRET=<openssl rand -hex 32>
JWT_ALGORITHM=HS256
JWT_REQUIRE_EXPIRATION=true

# local: เข้าสู่ระบบด้วย mock แทน portal
MOCK_LOGIN_ENABLED=true

CMIS_URL=http://localhost:8001
CMIS_SERVICE_BASE_PATH=/api
OFFICE_KU_API_URL=https://office.eng.kps.ku.ac.th
OFFICE_KU_API_TIMEOUT=30
OFFICE_KU_API_VERIFY_SSL=true

FRONTEND_URL=http://localhost:3001,http://localhost:3002
```

จากนั้นเริ่ม API:

```bash
php artisan serve
```

API จะอยู่ที่ `http://localhost:8000/api` และ health check พื้นฐานอยู่ที่ `http://localhost:8000/up`

หากต้องการรัน server, queue listener, log viewer และ Vite พร้อมกัน ใช้:

```bash
composer run dev
```

เมื่อใช้ `QUEUE_CONNECTION=database` ต้องมีตาราง `jobs`/`failed_jobs` และเปิด queue worker ไว้ตลอดเวลา หากเลือก database driver ให้ session หรือ cache ด้วย ต้องมีตารางของส่วนนั้นเช่นกัน ระบบตั้งใจให้นำเข้าเกรดทำงานเบื้องหลัง บนเครื่อง dev ที่ไม่ใช้ docker ให้รัน `composer run dev` (มี queue listener) หรือ `php artisan queue:work` ค้างไว้ ถ้าตั้ง `QUEUE_CONNECTION=sync` งานจะรันจบใน request ของการอัปโหลดแทน (ใช้ทดสอบได้ แต่ไฟล์ใหญ่อาจ timeout)

## Database setup

`database/migrations` คือโครงสร้างตั้งต้นของฐานข้อมูล 1 ไฟล์ต่อ 1 ตาราง (`2026_12_12_0000NN_create_<table>_table.php`) เรียงตามลำดับที่ตารางอ้างถึงกัน และ `database/seeders` ใส่ข้อมูลตั้งต้น ทุกไฟล์ใช้ `App\Database\TableMigration` (`app/Database/TableMigration.php`) ซึ่งทำงานดังนี้

- ถ้ายังไม่มีตาราง: สร้างใหม่ทั้งตาราง
- ถ้ามีตารางอยู่แล้ว: เพิ่มเฉพาะ column, index และ foreign key ที่ขาด ไม่แก้ type และไม่ลบ column ที่มีอยู่ ข้อมูลจึงไม่หาย (ก่อนเพิ่ม foreign key จะเช็กว่ามีแถวที่อ้างถึงข้อมูลที่ไม่มีอยู่หรือไม่ ถ้ามี migration จะหยุดและบอกจำนวน)

migration ไม่ลบตารางหรือ index ใด ๆ และไม่มีตาราง starter ของ Laravel ที่ระบบไม่ได้ใช้ (`users`, `password_reset_tokens`, `sessions`, `personal_access_tokens`, `cache`, `cache_locks`, `job_batches`): ระบบไม่มี login ของตัวเอง (ใช้ portal หรือ mock login ที่ออก JWT และเก็บ session ใน `auth_sessions`) ทุก route เป็น API ที่ไม่ใช้ session ของ Laravel cache ใช้ `CACHE_STORE=file` และไม่มีงานแบบ batch

ฐานข้อมูลใหม่:

```bash
php artisan migrate --seed
```

ฐานข้อมูลที่มีอยู่แล้ว (สร้างจาก SQL dump หรือจาก migration ชุดเก่า): รัน `php artisan migrate --force` ได้เลย ไฟล์ตั้งต้นจะเติมเฉพาะส่วนที่ขาด record ของ migration ชุดเก่าที่ค้างอยู่ในตาราง `migrations` ไม่มีผลอะไร ตาราง starter ที่ไม่ได้ใช้ข้างบนและ index ซ้ำ `idx_student_teacher_id` ที่ฐานข้อมูลเก่าอาจยังมีอยู่จะไม่ถูกลบ `schema:diff` จะแสดงเป็น `-` ให้ลบเองถ้าต้องการ

ข้อมูลตั้งต้น `php artisan db:seed --force` รันซ้ำได้ทุกเมื่อ:

- `ReferenceDataSeeder` จังหวัด อำเภอ ตำบล (`database/data/*.csv`) `sync_types` และ `import_types` — ถ้าแถวหายหรือถูกแก้จะถูกเติม/แก้กลับให้ตรงต้นฉบับ
- `MasterDataSeeder` คำนำหน้า ช่องทางรับเข้า ประเภทบันทึก ความสัมพันธ์ สถานภาพนิสิต สถานะย่อย และ `HighSchoolSeeder` โรงเรียน (`database/data/high_schools.csv`) — ค่าเริ่มต้นตามไฟล์ `master_data_*.xlsx` ของคณะ (ยกเว้นประเภทบันทึกและสถานะย่อย) ใส่เฉพาะตารางที่ยังว่าง ตารางที่มีข้อมูลแล้วจะไม่ถูกเพิ่มหรือแก้

แก้โครงสร้างตารางในไฟล์ตั้งต้นของตารางนั้น (`create_<table>_table.php`) ฐานข้อมูลใหม่จึงได้โครงสร้างล่าสุดจากไฟล์เดียว ส่วนฐานข้อมูลที่เคย migrate แล้วจะไม่รันไฟล์เดิมซ้ำ ให้เพิ่ม migration ไฟล์ใหม่ที่ปรับตารางเดิมคู่กันไปด้วย (ดูตัวอย่าง `2026_12_20_000001_add_student_sub_status_and_trim_student_statuses.php`):

- column, index หรือ foreign key ที่เพิ่ม: เรียก `up()` ของไฟล์ตั้งต้นซ้ำ จะเติมเฉพาะส่วนที่ขาด
- column ที่ตัดออก หรือ type, enum, nullable, default ที่เปลี่ยน: เขียนคำสั่งแก้ในไฟล์ใหม่ และต้องไม่มีผลกับฐานข้อมูลที่โครงสร้างตรงอยู่แล้ว

หลังแก้ให้ตรวจด้วย `php artisan schema:diff` ว่าไม่เหลือ `-` หรือ `~`

ตรวจว่าฐานข้อมูลตรงกับ migration หรือไม่ด้วย `php artisan schema:diff` (แค่แสดงผล ไม่แก้อะไร) แต่ละรายการบอกว่า `migrate` จะทำอะไร: `+` เพิ่มให้ ส่วน `-` (มีเกิน) และ `~` (type/nullable/default/collation ต่าง) `migrate` จะไม่แตะ ต้องตัดสินใจเองแล้วเขียน migration ใหม่ command จบด้วย exit code 1 ถ้ายังมี `-` หรือ `~` เหลือ ระหว่างตรวจจะสร้างตารางว่างชั่วคราว `schema_diff_tmp_*` เพื่ออ่าน type ของ column แล้วลบทิ้งทันที (ต้องมีสิทธิ์ CREATE/DROP แบบเดียวกับที่ `migrate` ใช้)

Portal login ต้องมีตาราง `auth_sessions` — `docker compose` บนเครื่อง dev ไม่รัน migrate ให้เอง จึงต้องรัน `docker compose exec -u www-data backend php artisan migrate --force` หนึ่งครั้งหลัง pull

ตารางที่ model ปัจจุบันใช้งาน ได้แก่:

```text
students, student_guardian_phone_histories,
titles, student_statuses, student_sub_statuses,
admission_channels, high_schools, relationships, notes, note_types,
imports, import_types, system_faculties, system_departments, sync_types,
syncs, provinces, districts, subdistricts
```

การเพิ่มนิสิตต้องส่ง `system_department_id` ที่เปิดใช้งาน รวมทั้ง `curriculum_id` และ `study_plan_id` จาก CMIS ระบบไม่ได้อนุมานภาควิชาจากแผนการเรียน

ประวัติการคำนวณผลการเรียนไม่ใช้ฐานข้อมูล ระบบบันทึกเป็นไฟล์ JSON แยกรายการตามรหัสนิสิตที่
`storage/app/private/data/grade_calculations/{student_code}/{calculation_id}.json`
และอ่านไฟล์เหล่านี้กลับมาแสดงในหน้าประวัติ

## Docker Compose

Compose stack ประกอบด้วย MySQL, phpMyAdmin, backend และ frontend โดยคาดว่า repository `education-web` อยู่ข้างกัน:

```text
parent-directory/
├── education-api/
└── education-web/
```

ไฟล์ env ของ API:

| ไฟล์ | ใช้กับ | Commit |
|---|---|---|
| `.env` | `php artisan serve` | ไม่ (ตัวอย่าง `.env.example`) |
| `.env.localdeploy` | ทดสอบ deploy ในเครื่อง | ไม่ (ตัวอย่าง `.env.localdeploy.example`) |
| `.env.production` | production | ไม่ (ตัวอย่าง `.env.production.example`) |

| Service | URL / port |
|---|---|
| Backend | `http://localhost:3009` |
| Frontend | `http://localhost:3008` |
| phpMyAdmin | `http://localhost:8080` (เปลี่ยนได้ด้วย `PHPMYADMIN_PORT`, `.env.localdeploy.example` ตั้งไว้ที่ `8081`) |
| MySQL | ใช้งานภายใน Compose network ที่ `mysql:3306` |

backend container กำหนด `SESSION_DRIVER=file`, `CACHE_STORE=file` และ `QUEUE_CONNECTION=database` ไว้โดยตั้งใจ และรัน queue worker (`php artisan queue:work`) ใน container เดียวกับ php-fpm/nginx (`docker/api/start.sh`) เพื่อให้ใช้ไฟล์ใน `storage` และ lock ของ file cache ชุดเดียวกัน งานนำเข้าเกรดจึงประมวลผลเบื้องหลัง หน้าเว็บ poll สถานะจนเสร็จ ต้องรัน `php artisan migrate --force` อย่างน้อยครั้งแรกเพื่อสร้างตาราง `jobs`/`failed_jobs` ดูสถานะ worker ได้ที่ `/api/health` (หัวข้อ `queue`) และงานที่ล้มเหลวด้วย `php artisan queue:failed`

`FRONTEND_URL` รองรับหลาย origin คั่นด้วย comma และใช้กำหนด CORS ส่วน `MOCK_LOGIN_FRONTEND_URL`/`MOCK_LOGIN_STUDENT_FRONTEND_URL` เป็นปลายทาง redirect หลัง mock login ค่า `VITE_API_URL` จะถูกฝังตอน build frontend จึงต้อง rebuild เมื่อ URL เปลี่ยน

รัน `artisan` ด้วย `-u www-data` เสมอ ถ้ารันเป็น root ไฟล์ log จะเป็นของ root แล้ว API จะตอบ 500 เพราะเขียน log ไม่ได้

### Local deploy

ใช้ทดสอบ deploy ทั้ง stack ในเครื่อง

ก่อนรันครั้งแรก:

1. วาง SQL dump ไว้ที่ `docker/db/*.sql` ไฟล์นี้ถูก `.gitignore` เพราะอาจมีข้อมูลนิสิตจริง
2. คัดลอก `.env.localdeploy.example` เป็น `.env.localdeploy` แล้วเติม `APP_KEY`, `DB_PASSWORD`, `JWT_SECRET`, `CMIS_URL` และ `PORTAL_MAIN_API_KEY`
3. ถ้า volume `dbdata` ถูกสร้างไปแล้ว การเพิ่ม dump ภายหลังจะไม่ทำให้ MySQL import ซ้ำโดยอัตโนมัติ

```bash
docker compose --env-file .env.localdeploy up -d --build
docker compose exec -u www-data backend php artisan migrate --force
```

### Production/staging

```bash
cp .env.production.example .env.production
docker compose --env-file .env.production up -d --build
docker compose exec -u www-data backend php artisan migrate --seed --force
```

`.env.production` ใช้เติมค่า `${...}` ใน `docker-compose.yml` เท่านั้น container ได้รับเฉพาะตัวแปรที่อยู่ใน `environment` ของ service (ดูหัวข้อในไฟล์ตัวอย่าง) รัน `migrate --seed --force` ทุกครั้งหลัง deploy ได้: ฐานข้อมูลใหม่จะได้ตารางและข้อมูลตั้งต้นครบ ฐานข้อมูลเดิมจะได้เฉพาะส่วนที่ขาด

ติดตั้งครั้งแรก (ฐานข้อมูลว่าง) หลังคำสั่งข้างบน ให้ admin login แล้ว sync ตามลำดับ:

1. คณะ (`POST /api/system-faculties/sync`) — ภาควิชาผูกได้เฉพาะกับคณะที่มีอยู่แล้ว
2. ภาควิชา (`POST /api/system-departments/sync`) — ผู้ใช้ที่ login ก่อนขั้นนี้ต้อง login ใหม่ ไม่อย่างนั้นภาควิชาใน token เป็นค่าว่าง
3. ปฏิทินการศึกษา (`POST /api/academic-calendars/sync`) — ถ้ายังไม่มี การนำเข้าเกรดตรวจได้แค่ปี ไม่ได้ตรวจว่าเทอมนั้นถึงแล้วหรือยัง

แผนการเรียนไม่ต้อง sync ก่อน การนำเข้าเกรดดึงจาก CMIS ให้เอง

เมื่อ release เปลี่ยนสิ่งที่ไฟล์เกรดของนิสิตเก็บ (เช่นเพิ่ม `credit_unit` ที่บอกว่าช่องฝึกงานนับเป็นชั่วโมง) ให้สร้างไฟล์ใหม่จากเกรดที่เก็บไว้ครั้งเดียวหลัง deploy เกรดที่นำเข้าไว้ไม่เปลี่ยน:

```bash
docker compose exec -u www-data backend php artisan grades:recalculate
```

## Authentication

| Route | การยืนยันตัวตน |
|---|---|
| `/up` | ไม่ใช้ JWT; Laravel built-in health route |
| `GET /api/health` | ไม่ใช้ JWT; ส่ง health token เมื่อต้องการรายละเอียด |
| `POST /api/auth/portal-login` | ไม่ใช้ JWT; รับ `exchangeToken`, `intranetToken` และ `role` จาก ENG Main (จำกัด 10 ครั้ง/นาที) |
| `/api/mock-login/*` | ไม่ใช้ JWT แต่เปิดได้เฉพาะเมื่อ `MOCK_LOGIN_ENABLED=true` (ทุก `APP_ENV`) บน production ต้องเป็น `false` ยกเว้นใช้แทน portal ชั่วคราวตอน ENG Main ล่ม ส่วน `MOCK_LOGIN_STUDENT_ENABLED=true` เปิดเฉพาะฝั่งนิสิต โดย staff ยังต้องเข้าผ่าน portal และ token นิสิตเรียกได้เฉพาะ endpoint ใน `mock_login.student_routes` ส่วน `/api/mock-login/system-teacher/{nontriId}?admin=1&department_head=1` เพิ่ม role `admin` / `department_head` ให้ token (หรือตั้ง `is_admin` / `is_department_head` ของผู้ใช้ใน `resources/mocks/mock-login.json`) และ `department_head` ใช้ไม่ได้เมื่อ `APP_ENV=production` |
| `/api/portal-main-student/*` | Header `X-API-KEY: <PORTAL_MAIN_API_KEY>` |
| `/api/dw/v1/*` | Header `X-API-KEY: <DW_API_KEY>` (read-only สำหรับระบบคลังข้อมูล) |
| `/api/*` อื่นทั้งหมด | Header `Authorization: Bearer <jwt-token>` |

JWT config อยู่ใน `config/jwt.php` รองรับ `JWT_SECRET`, `JWT_ALGORITHM`, `JWT_REQUIRE_EXPIRATION` และค่าเสริม `JWT_ISSUER`, `JWT_AUDIENCE`, `JWT_LEEWAY`

Claims ที่ระบบอ่าน ได้แก่ `sid`, `nontri_id`, `name`, `role`, `current_role`, `department_id`, `faculty_id`, `study_plan_id`, `iat` และ `exp` ทั้งนี้ middleware ปัจจุบันตรวจสอบความถูกต้องของ token แต่ยังไม่มี middleware แยกสิทธิ์ราย role ที่ระดับ route

### Portal login (KU All Login ผ่าน ENG Main)

1. ENG Main redirect มาที่ web `/auth/portal/{admin|teacher}?exchangeToken=…&intranetToken=…` แล้ว web ส่งต่อให้ `POST /api/auth/portal-login`
2. API อ่าน `sub`/`exp` จาก intranetToken → เรียก `get-role` (map ชื่อ role ด้วย `PORTAL_ROLE_MAP`) → เรียก `exchange-token` เป็นขั้นสุดท้ายเพราะใช้ได้ครั้งเดียว → หา department/faculty จาก CMIS teacher (`department_name` → `system_departments.th_name`)
3. บันทึกแถวใน `auth_sessions` (token ของ portal เข้ารหัสด้วย `APP_KEY` — เปลี่ยน `APP_KEY` แล้ว session ทั้งหมดจะใช้ไม่ได้) แล้วออก JWT ที่มี claim `sid` อายุไม่เกิน 8 ชั่วโมงหรือ `exp` ของ intranetToken
4. ทุก `PORTAL_RECHECK_SECONDS` (ค่าเริ่มต้น 120) `AuthenticateJwt` ตรวจ `get-role` และ `verify.php` ซ้ำ: ระบบกลางปฏิเสธ → 401 `{"code": "PORTAL_SESSION_ENDED"}` · ระบบกลางล่ม → ให้ผ่านและลองใหม่รอบถัดไป · role ที่ได้ล่าสุดใช้แทน claim `role` ใน JWT
5. `POST /api/auth/logout` ปิด session ของระบบนี้เท่านั้น ไม่เรียก `logout.php` ของ std-eng-auth-service เพราะจะเตะผู้ใช้ออกจากทุกระบบใน portal

token ที่ไม่มี `sid` (ออกโดย mock login) ใช้ได้เฉพาะตอน mock login เปิดอยู่ ค่าที่เกี่ยวข้องอยู่ใน `config/portal_auth.php` (`PORTAL_MAIN_API_URL`, `PORTAL_SYSTEM_ID`, `PORTAL_ROLE_MAP`, `ORG_AUTH_API_URL`, `PORTAL_VERIFY_SSL`, `PORTAL_CA_FILE`, `PORTAL_TIMEOUT`, `PORTAL_RECHECK_SECONDS`) และต้องส่งผ่าน `environment` ของ service ใน `docker-compose.yml` ด้วย

ทดสอบ flow ทั้งหมดด้วย `php artisan test --filter=PortalLoginTest` (ใช้ `Http::fake()` ไม่เรียกระบบจริง)

```bash
curl http://localhost:8000/api/me \
  -H "Authorization: Bearer <jwt-token>"
```

รูปแบบ response มาตรฐาน:

```json
{
  "success": true,
  "message": "OK",
  "data": {}
}
```

ทุก error ของ `/api/*` ตอบในรูปแบบเดียวกัน และ `message` เป็นภาษาไทยที่แสดงให้ผู้ใช้ได้ทันที:

```json
{
  "success": false,
  "code": "VALIDATION_FAILED",
  "message": "กรุณาระบุข้อมูล รหัสนิสิต",
  "errors": { "student_code": ["กรุณาระบุข้อมูล รหัสนิสิต"] }
}
```

- `422`: `code` เป็น `VALIDATION_FAILED`, `errors` แยกตาม field และ `message` คือข้อความแรกของ field แรก ข้อความ validation มาจาก `lang/th/validation.php` ที่เดียว
- `401`/`403`/`404`/`429` และ HTTP error อื่น: ใช้ข้อความจาก `abort()` หรือ `lang/th/errors.php` (`errors.http.*`) ไม่ส่งข้อความภาษาอังกฤษของ framework ออกไป
- `5xx`: `message` เป็น `errors.internal_server` ไม่เปิดเผยรายละเอียด exception และมี `request_id` แนบมาด้วย
- ทุก request ของ API มี header `X-Request-Id` และ id เดียวกันนี้อยู่ในทุกบรรทัดของ log ของ request นั้น ถ้าผู้ใช้แจ้ง "รหัสอ้างอิง" มา ให้ค้นด้วย `request_id` ใน `storage/logs`
- endpoint `/api/portal-main-student/*` เป็นข้อยกเว้น ยังใช้รูปแบบ error เดิมของ Laravel เพราะระบบ Portal Main พึ่งรูปแบบนั้นอยู่
- เมื่อ `APP_DEBUG=true` error ที่ไม่ได้คาดไว้ยังแสดง debug output ของ Laravel ตามปกติ

## กลุ่ม API

ดู route และ HTTP method ล่าสุดจาก source ได้ด้วย:

```bash
php artisan route:list --path=api --except-vendor
```

| กลุ่ม | Endpoint สำคัญ | หน้าที่ |
|---|---|---|
| Auth | `POST /api/auth/portal-login`, `POST /api/auth/logout` | เข้าสู่ระบบผ่าน ENG Main และออกจากระบบ (เฉพาะระบบนี้) |
| Current user | `GET /api/me` | อ่านข้อมูลผู้ใช้จาก JWT claims (role จาก session ที่ตรวจซ้ำล่าสุด) |
| Students | `/api/students` | ค้นหา ดู เพิ่ม แก้ไข และ soft delete นิสิต |
| Student advisor | `GET /api/students/by-advisor`, `GET /api/students/without-advisor`, `PATCH /api/students/advisor` | รายชื่อนิสิตและการมอบหมายอาจารย์ |
| Academic data | `GET /api/students/{id}/academic-overview`, `GET /api/students/{id}/unattempted-courses` | รวมข้อมูลเกรด แผน และรายวิชาที่ยังไม่เคยลง |
| JSON data | `GET /api/students/{id}/enrollments`, `/enrollment-statuses`, `/performance-summary` | อ่านผลลัพธ์ JSON รายคน |
| Student grades | `GET /api/students/{id}/grades`, `DELETE /api/students/{id}/grades` | ดูรายการเกรดที่เก็บไว้ (หนึ่งรายการต่อวิชาต่อภาค) และล้างเกรดทั้งหมด รายภาค หรือรายวิชา เฉพาะ admin |
| Grade calculation history | `GET /api/grade-calculations`, `POST /api/grade-calculations` | ดูประวัติทุก role และบันทึกผลจาก role student |
| Student import | `GET /api/students/import/template?curriculum_id={id}`, `POST /api/students/import` | ดาวน์โหลด template ตามหลักสูตรและ import นิสิตแบบ synchronous |
| Grade import | `GET /api/grades/import/template`, `POST /api/grades/import` | ดาวน์โหลด template และส่งงาน import เกรดเข้า queue |
| Import history | `GET /api/imports`, `GET /api/imports/{id}/result` | ติดตามและดาวน์โหลดผลการนำเข้า |
| Notes | `GET/POST /api/notes`, `DELETE /api/notes/{id}` | บันทึกช่วยจำของนิสิต |
| List of values | `GET /api/list-of-values/{type}` | ตัวเลือกสำหรับฟอร์มจาก DB หรือ CMIS |
| Curriculum | `GET /api/curriculum-categories`, `POST /api/study-plans/sync` | ส่งต่อข้อมูลแผนการเรียนจาก CMIS และ sync รายวิชา/โครงสร้างของแผนหนึ่งแผน (สร้าง JSON ของนิสิตในแผนใหม่เมื่อรายวิชาเปลี่ยน) |
| Master data | `/api/titles`, `/api/admission-channels`, `/api/high-schools`, `/api/relationships`, `/api/student-statuses`, `/api/note-types` | CRUD และเปลี่ยนสถานะข้อมูลอ้างอิง |
| Organization | `GET /api/system-faculties/all`, `GET /api/system-departments/all`, `POST .../sync`, `GET /api/syncs`, `GET /api/syncs/history` | ข้อมูลคณะ/ภาควิชา ผล sync ล่าสุดของแต่ละประเภท และประวัติ sync ทุกครั้ง |
| Portal Main | `/api/portal-main-student/*` | ตรวจสอบ ดึง และค้นหาผู้ใช้สำหรับระบบอื่น |
| Data Warehouse | `/api/dw/v1/*` | ส่งออกข้อมูลอ้างอิง นิสิต เกรด และแผนการเรียนแบบ read-only สำหรับ ETL (14 endpoints) |
| Health | `GET /api/health` | ตรวจ DB, migration, queue, storage, frontend และ external APIs |

ค่า `{type}` ของ list-of-values ที่รองรับ:

```text
titles, admission-channels, relationships, student-statuses,
study-semesters, note-types, import-types, high-schools, provinces,
districts, subdistricts, system-departments, system-faculties,
curriculums, study-plans, curriculum-personnel, students
```

รายละเอียด Portal Main API อยู่ที่ [`docs/portal-main-student-api.md`](docs/portal-main-student-api.md)

## การนำเข้า Excel

### นิสิต

`GET /api/students/import/template?curriculum_id={id}` ต้องระบุหลักสูตรก่อนดาวน์โหลด เพื่อให้ระบบสร้างชีต `Master Data` จากข้อมูลปัจจุบันและรายชื่ออาจารย์ของหลักสูตรนั้น โดย `Sheet1` มี dropdown สำหรับคำนำหน้า อาจารย์ที่ปรึกษา ช่องทางรับเข้า โรงเรียน ความสัมพันธ์ผู้ปกครอง และสถานภาพนิสิต ตั้งแต่แถว 3 ถึง 1002

`POST /api/students/import` ทำงานใน request เดียวและตอบกลับเป็นไฟล์ Excel สรุปผล พร้อม headers `X-Import-Id`, `X-Import-Total`, `X-Import-Success` และ `X-Import-Failed` ต้องส่ง `file`, `system_department_id`, `curriculum_id`, `curriculum_code`, `study_plan_id`, `study_plan_name_th` และ `is_international`

อาจารย์ที่ปรึกษาเป็นข้อมูลไม่บังคับ หากระบุในไฟล์ต้องเป็นชื่อหรือรหัสของอาจารย์ในหลักสูตรที่เลือก

ประเภทหลักสูตรของนิสิตใน Student Import มาจากหลักสูตรที่เลือกบนหน้าจอ ระบบใช้ `is_international` ของหลักสูตรนั้นกับนิสิตทุกแถวในไฟล์ จึงไม่ต้องระบุประเภทหลักสูตรซ้ำใน Excel

### เกรด

`POST /api/grades/import` สร้างรายการในตาราง `imports`, เก็บ source ที่ `imports/grades/{importId}/source.xlsx` แล้ว dispatch `ProcessGradeImport` จากนั้นผลลัพธ์จะอยู่ที่ `imports/grades/{importId}/result.xlsx` และดาวน์โหลดผ่าน `GET /api/imports/{id}/result`

ไฟล์ทั้งสองประเภทต้องเป็น `.xlsx` และมีขนาดไม่เกิน 20 MB

## Runtime files

ทุก path ด้านล่างอยู่ภายใต้ `storage/app/private/`:

```text
data/
├── study_plans/{studyPlanId}/
│   ├── courses.json
│   └── categories.json
├── grade_attempts/{studentId}.json
├── enrollments/{studentId}.json
├── enrollments_pass/{studentId}.json
├── enrollments_not_pass/{studentId}.json
├── enrollments_over/{studentId}.json
└── graph/
    ├── by_credit/{studentId}.json
    ├── by_semester/{studentId}.json
    └── by_group/{studentId}_{index}.json   (index เรียงจาก 1 ต่อเนื่อง)

imports/
├── students/{importId}/result.xlsx
└── grades/{importId}/
    ├── source.xlsx
    └── result.xlsx
```

ไฟล์เหล่านี้เป็น runtime data และอาจมีข้อมูลส่วนบุคคล ห้าม commit ลง Git และควรสำรอง/เคลื่อนย้ายผ่านช่องทางที่ทีมอนุมัติเท่านั้น Endpoint แบบ bundle จะคืน 404 เมื่อไม่พบทุก section หรือคืน `missing_sections` เมื่อพบข้อมูลเพียงบางส่วน

## Health check

`GET /api/health` ตรวจ `database`, `migrations`, `queue`, `storage`, `frontend`, `cmis` และ `personnel_api`

- `version` และ `commit` บอกว่า deploy ตัวไหนอยู่ แสดงเสมอโดยไม่ต้องใช้ token: `version` ตั้งใน `config/app.php` (เพิ่มเลขทุกครั้งที่ออกรุ่นใหม่) ส่วน `commit` อ่านจาก `.git` เอง จึงเปลี่ยนตามทุก `git pull`
- critical check ล้มเหลว: status `down`, HTTP 503
- external service ล้มเหลว: status `degraded`, HTTP 200
- ไม่มี health token: แสดงเฉพาะ `ok`, `skipped` และ `critical`
- ส่ง `?token=<HEALTH_TOKEN>` หรือ header `X-Health-Token`: แสดงรายละเอียด เวลา และ error เพิ่มเติม

ค่าที่เกี่ยวข้องคือ `HEALTH_TOKEN`, `HEALTH_FRONTEND_URL`, `HEALTH_QUEUE_WORKER_MAX_SILENCE`, `HEALTH_EXTERNAL_CACHE_SECONDS` และ `HEALTH_EXTERNAL_TIMEOUT`

## Project structure

```text
app/
├── Actions/Students/        # use case การบันทึกนิสิตและมอบหมายอาจารย์
├── Contracts/               # interface สำหรับ CMIS/Teacher API
├── Enums/                   # ประเภท list-of-values
├── Http/
│   ├── Controllers/Api/     # HTTP endpoints
│   ├── Middleware/          # JWT และ Portal Main API key
│   ├── Requests/            # validation ของ request
│   └── Responses/           # ตัวแปลง response ของ resource
├── Jobs/                    # งาน queue สำหรับ import เกรด
├── Models/                  # Eloquent models ของ education_dss
└── Services/
    ├── Grades/              # อ่าน import, คำนวณเกรด และสร้าง JSON
    ├── PortalMain/          # query สำหรับ Portal Main
    ├── Storage/             # อ่าน/เขียน JSON แบบ local
    ├── Students/            # query, import และ academic overview
    └── StudyPlans/          # ดึง/เก็บ snapshot แผนการเรียน

config/                      # JWT, CMIS, CORS, health, mock login ฯลฯ
database/migrations/         # โครงสร้างทุกตาราง
database/seeders/            # ข้อมูลตั้งต้น (ข้อมูลที่อยู่ใน database/data/*.csv)
docs/                        # เอกสาร integration เพิ่มเติม
resources/templates/         # Excel templates
resources/mocks/             # mock users สำหรับ development
routes/api.php               # API routes
storage/app/private/         # JSON และไฟล์ import ที่สร้างขณะทำงาน
```

## Testing และ code style

ขั้นตอนตรวจงานก่อนส่งอยู่ใน [`AGENTS.md`](AGENTS.md)

```bash
composer test
# หรือ
php artisan test

./vendor/bin/pint --test
```

`phpunit.xml` รัน test ด้วย SQLite in-memory, array cache/session และ sync queue test อยู่ใน `tests/Feature` (สิทธิ์การเข้าถึง, import, การสร้างไฟล์ผลการเรียน, OpenAPI, รูปแบบ error ฯลฯ) การเปลี่ยน business logic ควรเพิ่มหรือแก้ test ไปพร้อมกัน และให้ `pint --test` ผ่านก่อน push

## ER diagram

แผนภาพนี้อ้างอิงความสัมพันธ์ที่ model ใช้งาน ความเป็น foreign key จริงอาจต่างกันตาม SQL dump ของแต่ละ environment

```mermaid
erDiagram
    STUDENTS {
        int id PK
        string student_code UK
        string teacher_id "external CMIS id"
        int curriculum_id "external CMIS id"
        int study_plan_id "external CMIS id"
        int title_id FK
        int student_status_id FK
        int student_sub_status_id FK
        int admission_channel_id FK
        int high_school_id FK
        int system_department_id FK
        int guardian_title_id FK
        int guardian_relationship_id FK
    }
    STUDENT_GUARDIAN_PHONE_HISTORIES {
        int id PK
        int student_id FK
        string old_phone
        string new_phone
    }
    NOTES {
        int id PK
        int student_id FK
        int note_type_id FK
    }
    TITLES {
        int id PK
    }
    STUDENT_STATUSES {
        int id PK
    }
    STUDENT_SUB_STATUSES {
        int id PK
        int student_status_id FK
        string sub_status_name
    }
    ADMISSION_CHANNELS {
        int id PK
    }
    RELATIONSHIPS {
        int id PK
    }
    NOTE_TYPES {
        int id PK
    }
    HIGH_SCHOOLS {
        int id PK
        int subdistrict_id FK
    }
    PROVINCES {
        int id PK
    }
    DISTRICTS {
        int id PK
        int province_id FK
    }
    SUBDISTRICTS {
        int id PK
        int district_id FK
    }
    IMPORT_TYPES {
        int id PK
    }
    IMPORTS {
        int id PK
        int import_type_id FK
    }
    SYSTEM_FACULTIES {
        int id PK
        int sync_id
    }
    SYSTEM_DEPARTMENTS {
        int id PK
        int system_faculty_id FK
        int sync_id
    }
    SYNC_TYPES {
        int id PK
    }
    SYNCS {
        int id PK
        int sync_type
    }

    TITLES ||--o{ STUDENTS : title
    TITLES ||--o{ STUDENTS : guardian_title
    STUDENT_STATUSES ||--o{ STUDENTS : status
    STUDENT_STATUSES ||--o{ STUDENT_SUB_STATUSES : sub_status
    STUDENT_SUB_STATUSES ||--o{ STUDENTS : sub_status
    ADMISSION_CHANNELS ||--o{ STUDENTS : admission_channel
    RELATIONSHIPS ||--o{ STUDENTS : guardian_relationship
    HIGH_SCHOOLS ||--o{ STUDENTS : high_school
    SYSTEM_DEPARTMENTS ||--o{ STUDENTS : department
    STUDENTS ||--o{ NOTES : has
    STUDENTS ||--o{ STUDENT_GUARDIAN_PHONE_HISTORIES : tracks
    NOTE_TYPES ||--o{ NOTES : categorizes
    PROVINCES ||--o{ DISTRICTS : has
    DISTRICTS ||--o{ SUBDISTRICTS : has
    SUBDISTRICTS ||--o{ HIGH_SCHOOLS : located_in
    IMPORT_TYPES ||--o{ IMPORTS : categorizes
    SYSTEM_FACULTIES ||--o{ SYSTEM_DEPARTMENTS : has
    SYNC_TYPES ||--o{ SYNCS : categorizes
    SYNCS ||--o{ SYSTEM_FACULTIES : updates
    SYNCS ||--o{ SYSTEM_DEPARTMENTS : updates
```

`curriculum_id`, `study_plan_id` และ `teacher_id` ใน `students` เป็นรหัสจากระบบภายนอก จึงไม่มี model ปลายทางภายในโปรเจกต์นี้

## Advisor Dashboard กับ student_dw

หน้า Advisor Dashboard และ Department Dashboard (`/api/students/advisor-summary` และ `/api/students/department-dashboard`)
อ่านข้อมูลนิสิตจาก `student_dw` เวอร์ชัน 1.2: อาจารย์ที่ปรึกษา สถานะ ชั้นปี GPAX เกรด แผนการเรียน และสถานะตามแผน
ที่ยังมาจาก Education มีแค่รหัสนิสิตในระบบ (ใช้กดเปิดหน้านิสิต) รหัสวิชาสำหรับถามวิชาที่ต้องเรียนก่อน สิทธิ์ผู้ใช้
และปฏิทินการศึกษา ภาควิชาจับคู่ด้วยเลข โดย `dim_department.department_key` ต้องเป็นเลขเดียวกับ `system_departments.id` ของ Education และอาจารย์จับคู่ `dim_advisor.advisor_code` กับรหัสผู้ใช้ (nontri id)
ตั้งค่า `ADVISOR_DW_HOST`, `ADVISOR_DW_PORT`, `ADVISOR_DW_DATABASE`,
`ADVISOR_DW_USERNAME`, `ADVISOR_DW_PASSWORD` ด้วยค่าฐานรายงานของแต่ละ environment
และให้ Education API เข้าถึง host ของฐานรายงานได้ ถ้าไม่ได้ตั้ง `ADVISOR_DW_HOST` dashboard จะเปิดได้แต่ไม่มีข้อมูล

ตั้งค่าชุดเดียวกันได้ทั้งในเครื่องและบน server

- ในเครื่องที่ใช้ MySQL ของ Compose ตัวเดียวกับ Education และมี `student_dw` อยู่ใน MySQL ตัวนั้น ให้ใช้
  `ADVISOR_DW_HOST=mysql` และพอร์ต `3306` หากรันฐานรายงานแยก ให้ใช้ host หรือชื่อ service ที่ container
  `backend` เข้าถึงได้ ใส่ค่าใน `.env.localdeploy` แล้วสร้าง container `backend` ใหม่เพื่อรับค่าที่เปลี่ยน
- บน server ให้ตั้งค่าสำหรับ MySQL ของสภาพแวดล้อมนั้นผ่าน environment ของ Education API
  โดยใช้เพียงชื่อ host ใน `ADVISOR_DW_HOST` และแยกพอร์ตไว้ที่ `ADVISOR_DW_PORT`

| พารามิเตอร์ | ข้อมูลที่ API คืน |
|---|---|
| `scope=advisor` (ค่าเริ่มต้น) | นิสิตกำลังศึกษาที่อาจารย์ผู้ล็อกอินรับผิดชอบ |
| `scope=department` | นิสิตกำลังศึกษาในภาคตาม `department_id` ที่ Education รับจากโปรไฟล์ผู้ใช้ ต้องมีสิทธิ์ `department_head` จาก ENG Main |

ค่าเริ่มต้นของ `PORTAL_ROLE_MAP` ไม่มี mapping ของหัวหน้าภาค เมื่อ ENG Main ระบุชื่อสิทธิ์หัวหน้าภาค ให้เพิ่ม mapping ชื่อนั้นไปยัง `department_head` ใน
`PORTAL_ROLE_MAP` ของเซิร์ฟเวอร์เอง และคงสิทธิ์ `teacher` สำหรับการเข้าใช้งานระบบจากหน้าอาจารย์

- ตารางวิชาค้างใช้รหัสวิชาและรุ่นที่มีข้อมูลจริง นับคนหนึ่งครั้งต่อวิชาและรุ่น สาเหตุอ้างอิงสถานะวิชาในแผนและ `dim_grade.is_pass`, `dim_grade.is_withdrawn`
- เวอร์ชัน 1.2 แยกการลงทะเบียน audit ออกจาก credit และแยกหน่วย credits/hours การเรียน audit และชั่วโมงฝึกงานไม่ถูกนำไปคำนวณ GPA
- สถานะและอาจารย์ที่ปรึกษาย้อนหลังอ้างอิง `fact_student_term_snapshot` ของปีและภาคที่เลือก วิชาที่ถึงกำหนดอ้างอิง `planned_term_key` และสถานะวิชาปัจจุบันอ้างอิง `fact_student_plan.is_on_plan` และ `plan_course_status`
- ปีและภาคการศึกษาอ้างอิง `dim_academic_term` (ภาคต้น ปลาย และฤดูร้อน) ส่วนวันที่เริ่มและสิ้นสุดภาคยังใช้ปฏิทินการศึกษาที่ซิงก์จาก CMIS
- รายชื่อนิสิตและสัดส่วนตามแผนใช้ snapshot ของภาคที่เลือก หรือ snapshot ล่าสุดเมื่อเลือกทุกปีการศึกษา
- ช่วง GPAX คำนวณจาก `gpax_cumulative` ของ snapshot โดยตรง พร้อม `gpax_latest_result_term` และ `gpax_reference_term` เพื่อบอกภาคล่าสุดที่มีผลการเรียนจริงและภาคของข้อมูลทะเบียน ส่วนกลุ่มเสี่ยงยังใช้ `is_at_risk` ของ snapshot และ GPA รายชั้นปีคำนวณจากหน่วยกิตที่นับเกรดในทุกชั้นปีที่มีข้อมูล
- ปฏิทินของหลักสูตรจับคู่กับ CMIS ผ่าน `map_source_course` หากตรวจสอบไม่ได้จะแสดงในกลุ่มไม่ทราบปฏิทิน
- ผู้จบการศึกษาสะสมใช้ snapshot ล่าสุดของแต่ละคนจนถึงภาคที่เลือก ส่วนยอดผู้จบในภาพรวมรายภาคนับเฉพาะ snapshot ของภาคนั้น
- คอลัมน์วิชาที่ต้องเรียนก่อนอ่านเงื่อนไขตาม `subject_id` ของเวอร์ชันที่อยู่ในแผน หน้าเว็บเรียก `POST /api/students/advisor-dashboard/prerequisites` ให้ Education ดึงจาก CMIS เป็นชุด

`GET /api/students/advisor-dashboard/source-status/cmis` ตรวจว่า CMIS ตอบคำขอวิชาที่ต้องเรียนก่อนได้หรือไม่ (`ready`, `unavailable` หรือ `not_configured`) หน้าเว็บใช้ผลนี้ในคอลัมน์วิชาที่ต้องเรียนก่อน

Education ไม่มีตารางของตัวเองใน `student_dw` และไม่เขียนลงฐานนี้ ตัว API อ่านอย่างเดียว บัญชีใน `ADVISOR_DW_USERNAME` จึงต้องการสิทธิ์ `SELECT` เท่านั้น
