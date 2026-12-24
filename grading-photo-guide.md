# Grading photo guide / গ্রেডিং ছবি নির্দেশিকা

This guide is for the people who take and grade photos of recyclable material, at an EcoCycle center or at
another sorting place, so that a grade-suggestion model (A / B / C) can be trained later. Bangla follows the English.

এই নির্দেশিকা তাঁদের জন্য, যাঁরা পুনর্ব্যবহারযোগ্য উপকরণের ছবি তোলেন ও গ্রেড দেন (EcoCycle সেন্টারে বা অন্য কোনো বাছাইয়ের জায়গায়), যাতে পরে A / B / C গ্রেড সুপারিশের মডেল তৈরি করা যায়। ইংরেজির পরে বাংলা অংশ আছে।

---

## English

### 1. The rules that matter most

- **A person decides every grade.** Grade what you see, the way you would at the counter. Never copy a grade
  from the app's suggestion, from another photo or from a guess.
- **Only real photos of real lots.** No photos from the internet, no edited or generated pictures, no staged
  "example" piles.
- **Ask first.** Photograph only where the place agreed, and only if nobody in the picture objects. Mark
  `permission` as `yes` only when that is true.
- **No people, no personal details.** Keep faces, hands with rings, name tags, receipts, phone numbers, house
  numbers and vehicle plates out of the frame. The import script removes the hidden data in the file
  (location, phone model, time), but it **cannot read text inside the picture**: check that yourself.

### 2. What the grades mean

These are the same grades staff choose at the EcoCycle counter.

| Grade | Meaning | Typical signs |
|---|---|---|
| **A** | Clean, dry and sorted | One material only, no food or soil, no water |
| **B** | A little dirt or mixing | Some labels, caps or a few items of another material; light dust |
| **C** | Needs cleaning or sorting | Food left inside, wet, muddy, mixed with other materials, damaged |

"Rejected" (cannot be recycled) is never used for training. Do not photograph rejected lots for this purpose.

### 3. What one "lot" is

A lot is one bag, bale, box or batch that gets **one** grade. Give each lot its own `lot_id` (for example
`L001`). Take **2 to 4 photos per lot**, all with the same grade:

1. the whole lot from about 1 m, in daylight or good light;
2. a closer photo of the surface (about 40 cm);
3. if possible, one photo with the lot opened or spread out.

All photos of one lot are kept together, so the model is never tested on a lot it has already seen.

### 4. How to take the photo

- Light: daylight or bright, even light. No flash straight on shiny plastic or glass.
- Background: plain floor or a sheet; the material should fill most of the picture.
- Sharp: hold still, tap to focus. Delete blurred photos.
- Size: the phone's normal camera; no filters, no beauty mode, no zoom beyond 2x.

### 5. How many photos are needed

The target **per material and per grade** before a model is worth training:

- **200 photos**
- from **50 different lots**
- at **3 or more different places**

So one material needs about 600 photos (A, B and C). Grade C and A photos are usually the hardest to collect:
watch the progress table and photograph what is missing. The admin page "AI grading accuracy" shows the
progress; nothing is trained automatically.

### 6. Second opinions

For some lots (about 1 in 5), ask a second person to grade the same lot without seeing the first grade, and
write it in `second_grade`. The import script reports how often the two people agree. If A and C are often
confused between people, agree on the meaning of the grades first: a model cannot be better than its graders.

### 7. The spreadsheet (CSV)

Put all photos in one folder and make a CSV file (UTF-8) with one row per photo:

| Column | Example | Notes |
|---|---|---|
| `file` | `lot001_1.jpg` | file name inside the folder |
| `material` | `plastic` | `plastic`, `paper`, `metal`, `glass`, `organic`, `e-waste`, `general-waste`, `construction`, `hazardous` |
| `grade` | `B` | `A`, `B` or `C` |
| `lot_id` | `L001` | the same for every photo of the lot |
| `place_code` | `P1` | a short code, never an address |
| `date` | `2026-12-24` | the day of the photo, `YYYY-MM-DD` |
| `grader_code` | `G1` | a short code, never a name |
| `second_grade` | `B` | optional |
| `permission` | `yes` | only `yes` is accepted |

Then, in the `ml` folder:

```
python scripts/import_grading_photos.py import <photo folder> <photos.csv> --dry-run   # check only
python scripts/import_grading_photos.py import <photo folder> <photos.csv>             # copy
python scripts/import_grading_photos.py progress                                       # the table
```

Rows with a problem are listed with the reason (missing photo, wrong grade, duplicate photo, missing
permission, future date, ...) and are not imported. Fix the CSV and run it again.

---

## বাংলা

### ১. সবচেয়ে জরুরি নিয়ম

- **প্রতিটি গ্রেড একজন মানুষ ঠিক করবেন।** কাউন্টারে যেমন দেন, চোখে যা দেখছেন সেই অনুযায়ী গ্রেড দিন। অ্যাপের সুপারিশ, অন্য ছবি বা অনুমান থেকে কখনো গ্রেড নকল করবেন না।
- **শুধু আসল লটের আসল ছবি।** ইন্টারনেটের ছবি, এডিট করা বা কৃত্রিমভাবে তৈরি ছবি, কিংবা সাজিয়ে রাখা "নমুনা" স্তূপ চলবে না।
- **আগে অনুমতি নিন।** যে জায়গা রাজি হয়েছে শুধু সেখানে ছবি তুলুন, আর ছবিতে থাকা কেউ আপত্তি করলে তুলবেন না। সত্যিই অনুমতি থাকলে তবেই `permission` ঘরে `yes` লিখুন।
- **মানুষ বা ব্যক্তিগত তথ্য নয়।** মুখ, আংটি পরা হাত, নামের ব্যাজ, রসিদ, ফোন নম্বর, বাড়ির নম্বর ও গাড়ির নম্বরপ্লেট ছবির বাইরে রাখুন। ইমপোর্ট স্ক্রিপ্ট ফাইলের লুকানো তথ্য (অবস্থান, ফোনের মডেল, সময়) মুছে দেয়, কিন্তু **ছবির ভেতরের লেখা পড়তে পারে না**: সেটা নিজে দেখে নিন।

### ২. গ্রেডের অর্থ

EcoCycle কাউন্টারে কর্মীরা যে গ্রেড বেছে নেন, এগুলো সেই একই গ্রেড।

| গ্রেড | অর্থ | সাধারণ লক্ষণ |
|---|---|---|
| **A** | পরিষ্কার, শুকনো ও বাছাই করা | একটিই উপকরণ, খাবার বা মাটি নেই, পানি নেই |
| **B** | সামান্য ময়লা বা মিশ্রণ | কিছু লেবেল, ঢাকনা বা অন্য উপকরণের কয়েকটি জিনিস; হালকা ধুলা |
| **C** | পরিষ্কার বা বাছাই করা দরকার | ভেতরে খাবার, ভেজা, কাদা, অন্য উপকরণের সাথে মেশানো, ক্ষতিগ্রস্ত |

"বাতিল" (পুনর্ব্যবহারযোগ্য নয়) প্রশিক্ষণে কখনো ব্যবহার হয় না। এই কাজের জন্য বাতিল লটের ছবি তুলবেন না।

### ৩. একটি "লট" কী

লট মানে একটি ব্যাগ, বেল, বাক্স বা ব্যাচ, যার জন্য **একটিই** গ্রেড। প্রতিটি লটকে আলাদা `lot_id` দিন (যেমন `L001`)। **প্রতি লটে ২ থেকে ৪টি ছবি** তুলুন, সবগুলোর গ্রেড একই:

১. প্রায় ১ মিটার দূর থেকে পুরো লট, দিনের আলোয় বা ভালো আলোয়;
২. উপরিভাগের কাছ থেকে একটি ছবি (প্রায় ৪০ সেমি);
৩. সম্ভব হলে লট খুলে বা ছড়িয়ে একটি ছবি।

একটি লটের সব ছবি একসাথে রাখা হয়, যাতে আগে দেখা কোনো লট দিয়ে মডেলকে পরীক্ষা করা না হয়।

### ৪. কীভাবে ছবি তুলবেন

- আলো: দিনের আলো বা উজ্জ্বল, সমান আলো। চকচকে প্লাস্টিক বা কাচে সরাসরি ফ্ল্যাশ নয়।
- পটভূমি: সাধারণ মেঝে বা একটি চাদর; ছবির বেশির ভাগ জুড়ে উপকরণ থাকবে।
- স্পষ্টতা: হাত স্থির রাখুন, ফোকাস করতে ট্যাপ করুন। ঝাপসা ছবি মুছে ফেলুন।
- সাধারণ ক্যামেরা: কোনো ফিল্টার বা বিউটি মোড নয়, ২x-এর বেশি জুম নয়।

### ৫. কতগুলো ছবি দরকার

মডেল প্রশিক্ষণের আগে **প্রতিটি উপকরণ ও প্রতিটি গ্রেডের** জন্য লক্ষ্য:

- **২০০টি ছবি**
- **৫০টি আলাদা লট** থেকে
- **৩ বা তার বেশি আলাদা জায়গায়**

অর্থাৎ একটি উপকরণের জন্য প্রায় ৬০০টি ছবি (A, B ও C)। সাধারণত C আর A গ্রেডের ছবি জোগাড় করা সবচেয়ে কঠিন: অগ্রগতির টেবিল দেখে যা কম আছে তার ছবি তুলুন। অ্যাডমিনের "AI grading accuracy" পাতায় অগ্রগতি দেখা যায়; কোনো কিছু স্বয়ংক্রিয়ভাবে প্রশিক্ষণ হয় না।

### ৬. দ্বিতীয় মতামত

কিছু লটের (প্রায় ৫টিতে ১টি) জন্য দ্বিতীয় একজনকে প্রথম গ্রেড না দেখিয়ে একই লটের গ্রেড দিতে বলুন, এবং তা `second_grade` ঘরে লিখুন। ইমপোর্ট স্ক্রিপ্ট দুজনের মত কতবার মেলে তা জানায়। দুজনের মধ্যে প্রায়ই A আর C গুলিয়ে গেলে আগে গ্রেডের অর্থ নিয়ে একমত হোন: গ্রেড দেওয়া মানুষদের চেয়ে মডেল ভালো হতে পারে না।

### ৭. স্প্রেডশিট (CSV)

সব ছবি একটি ফোল্ডারে রাখুন এবং প্রতিটি ছবির জন্য এক সারি করে একটি CSV ফাইল (UTF-8) বানান। কলামের নাম ইংরেজিতেই থাকবে (উপরের ইংরেজি অংশের ৭ নম্বর টেবিল দেখুন):

`file, material, grade, lot_id, place_code, date, grader_code, second_grade, permission`

- `material`: `plastic`, `paper`, `metal`, `glass`, `organic`, `e-waste`, `general-waste`, `construction`, `hazardous`
- `grade`: `A`, `B` বা `C`
- `place_code` ও `grader_code`: ছোট কোড (যেমন `P1`, `G1`), কখনো ঠিকানা বা নাম নয়
- `date`: `YYYY-MM-DD`
- `permission`: শুধু `yes` গ্রহণ করা হয়

তারপর `ml` ফোল্ডারে উপরের ইংরেজি অংশের কমান্ডগুলো চালান (প্রথমে `--dry-run` দিয়ে শুধু যাচাই)। কোনো সারিতে সমস্যা থাকলে কারণসহ দেখানো হয় (ছবি নেই, ভুল গ্রেড, একই ছবি দুবার, অনুমতি নেই, ভবিষ্যতের তারিখ, ...) এবং সেটি ইমপোর্ট হয় না। CSV ঠিক করে আবার চালান।
