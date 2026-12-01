# UniFind — Campus Lost & Found Board

A beginner-friendly college mini-project built using **PHP, HTML, CSS and MySQL**. It runs locally using **XAMPP**. No framework or external library is needed.

## Features
- Student registration, sign in (`login.php`), and sign out (`logout.php`) using password hashing (`password_hash` / `password_verify`) and PHP sessions.
- Role-based access:
  - **Student (`student`)**: Report Lost or Found items, browse active listings, resolve their own items, and view their personal item history.
  - **Site Admin (`admin`)**: Moderate all active/resolved listings, delete spam listings, and manage user roles in `admin.php`.
- Dedicated Profile & History page (`profile.php`) showing account details, activity counts, display name editing, and a filterable history of Active and Resolved items.
- Search by item name, location, or description, filter by Lost/Found or category, sort, paginate, and switch between Table and Card Grid views.
- Attach item photos (JPG/PNG/WebP/GIF up to 2 MB), edit listings (`edit_item.php`), view item detail modals, and submit/approve Claim inquiries.
- Campus location suggestions, Dark Mode toggle, and CSV export on `admin.php`.
- Responsive desktop/mobile layout, prepared SQL statements, escaped output, and CSRF protection.

## Setup (Windows + XAMPP)
1. Install and open XAMPP.
2. Start **Apache** and **MySQL**.
3. Open `C:\xampp\htdocs\`.
4. Create a folder named `Unifind` (or `lost_found`).
5. Copy all project files (`index.php`, `login.php`, `register.php`, `logout.php`, `profile.php`, `admin.php`, `edit_item.php`, `config.php`, `layout.php`, `styles.css`) into that folder.
6. Visit `http://localhost/Unifind/`.
7. Sign up as a student on `register.php`, or sign in with the seeded default admin account (`admin@unifind.edu` / `admin123`) and change its password/role as needed.

On first run, the PHP application automatically creates the `campus_portal` database, the `users` and `items` tables, and seeds a default admin account if none exists.

### Database credentials
The default connection in `config.php` is:

```php
$conn = new mysqli('localhost', 'root', '');
```

If your MySQL account has a password or a different username, update this line in `config.php`.

## Database structure

Database: `campus_portal`

Table: `users`

| Column | Type |
|---|---|
| id | INT AUTO_INCREMENT PRIMARY KEY |
| name | VARCHAR(100) NOT NULL |
| email | VARCHAR(150) NOT NULL UNIQUE |
| password_hash | VARCHAR(255) NOT NULL |
| role | VARCHAR(20) NOT NULL DEFAULT 'student' |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |

Table: `items`

| Column | Type |
|---|---|
| id | INT AUTO_INCREMENT PRIMARY KEY |
| item_name | VARCHAR(100) NOT NULL |
| category | VARCHAR(50) NOT NULL DEFAULT 'Other' |
| description | VARCHAR(255) NULL |
| status | VARCHAR(20) NOT NULL |
| location | VARCHAR(100) NOT NULL |
| contact | VARCHAR(100) NOT NULL |
| user_id | INT NULL (FK -> users.id) |
| is_resolved | TINYINT(1) NOT NULL DEFAULT 0 |
| resolved_at | TIMESTAMP NULL |
| resolved_by | INT NULL (FK -> users.id) |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |

You can also import `database.sql` through phpMyAdmin if you prefer to create the database manually.

## Project structure

```text
Unifind/
├── index.php
├── login.php
├── register.php
├── logout.php
├── profile.php
├── admin.php
├── config.php
├── layout.php
├── styles.css
├── database.sql
└── README.md
```
