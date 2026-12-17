# AVAAITOR — GitHub + Render + Cron-job.org

এই প্যাকেজে Render-এর জন্য deployment files যোগ করা হয়েছে। মূল frontend/backend source অক্ষত রাখা হয়েছে।

## কীভাবে 24/7 website online রাখবেন

Render Free Web Service 15 মিনিট inbound traffic না পেলে sleep করে। Cron-job.org থেকে প্রতি 10 মিনিটে নিচের URL-এ GET request পাঠালে service নিয়মিত inbound traffic পাবে:

`https://YOUR-RENDER-SERVICE.onrender.com/api/ping`

Expected response:
```json
{"pong":true,"time":"..."}
```

**মনে রাখবেন:** Cron ping Render-এর sleep ঠেকাতে সাহায্য করে; এটি uptime guarantee নয়। Render Free plan-এ প্রতি workspace-এ মোট 750 free instance-hours/month থাকে। একটিমাত্র service-কে 31 দিন জাগিয়ে রাখলে প্রায় 744 ঘণ্টা লাগবে। একই workspace-এর অন্য Free service-ও এই quota ব্যবহার করে। নিরবচ্ছিন্ন production availability-এর জন্য paid Render instance ব্যবহার করুন।

## 1) GitHub-এ আপলোড

1. ZIP extract করুন।
2. Extract করা folder-এর সব ফাইল GitHub repository-র root-এ upload/push করুন।
3. `Dockerfile`, `render.yaml`, `.htaccess` root-এ আছে কিনা দেখুন।
4. Real `.env`, database password বা API secret GitHub-এ commit করবেন না।

## 2) Render deploy

1. Render Dashboard → New → Blueprint অথবা New Web Service।
2. GitHub repository connect করুন।
3. Blueprint ব্যবহার করলে `render.yaml` detect হবে।
4. Service-এর Runtime Docker, Dockerfile path `./Dockerfile` এবং health check `/api/ping` হবে।
5. Environment variables-এ নিচের database তথ্য দিন:
   - `DB_HOST`
   - `DB_PORT` (সাধারণত 3306)
   - `DB_NAME`
   - `DB_USER`
   - `DB_PASS`
   - `APP_URL` = Render-এর HTTPS URL
6. Deploy শেষ হলে `https://YOUR-RENDER-SERVICE.onrender.com/api/ping` খুলে `pong: true` দেখুন।

Database অবশ্যই আলাদা reachable MySQL hosting-এ থাকতে হবে। Render এই Blueprint-এ MySQL database তৈরি করে না। `backend/database/schema.sql` আপনার MySQL database-এ import করুন। প্রয়োজনে `seed.sql` আলাদাভাবে ব্যবহার করুন।

## 3) Cron-job.org সেটআপ

1. https://cron-job.org/ এ account খুলে Login করুন।
2. Create cronjob চাপুন।
3. Title: `AVAAITOR Render Keep Alive`
4. URL: `https://YOUR-RENDER-SERVICE.onrender.com/api/ping`
5. Request method: `GET`
6. Schedule: Every 10 minutes (`*/10 * * * *`)।
7. Save করুন এবং execution history-তে HTTP 200 / সফল response নিশ্চিত করুন।

Cron-job.org-এর schedule timezone/cron mode UI অনুযায়ী সেট করুন; 10-minute interval বেছে নেওয়াই যথেষ্ট।

## 4) Important

- Keepalive কেবল Render Web Service-কে inbound request দিয়ে জাগিয়ে রাখে; database, external WebSocket gateway বা আলাদা game engine-কে 24/7 চালু করে না।
- Render Free service যেকোনো সময় restart হতে পারে এবং free quota শেষ হলে suspend হতে পারে।
- এই source-এ PHP API আছে; Dockerfile Apache + PHP 8.2 + PDO MySQL ব্যবহার করে।
- `APP_KEY` এবং `JWT_SECRET` Render Blueprint-এ generate হয়।
- আগে থেকে deploy করা service থাকলে GitHub push-এর পর Render auto-deploy করবে (যদি auto deploy চালু থাকে)।

## Files added

- `Dockerfile` — PHP + Apache runtime
- `.htaccess` — frontend route + `/api/*` routing
- `render.yaml` — Render Blueprint
- `.gitignore` — local secrets/logs exclude
