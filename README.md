# UniFind — Campus Lost & Found Board

A beginner-friendly college mini-project built using **PHP, HTML, CSS and MySQL**. It runs locally using **XAMPP**. No framework or external library is needed.

## Features
- Post Lost or Found items.
- View active listings, newest first.
- Search by item name or location.
- Filter by Lost or Found.
- Mark a listing as Resolved (delete it).
- Responsive desktop/mobile layout.
- Prepared SQL statements, escaped output and CSRF protection.

## Setup (Windows + XAMPP)
1. Install and open XAMPP.
2. Start **Apache** and **MySQL**.
3. Open `C:\xampp\htdocs\`.
4. Create a folder named `lost_found`.
5. Copy `index.php` from this project into that folder.
6. Visit `http://localhost/lost_found/`.

On first run, the PHP application automatically creates the `campus_portal` database and `items` table.

### Database credentials
The default connection is:

```php
$conn = new mysqli('localhost', 'root', '');
```

If your MySQL account has a password or a different username, change this line in `index.php`.

## Database structure

Database: `campus_portal`  
Table: `items`

| Column | Type |
|---|---|
| id | INT AUTO_INCREMENT PRIMARY KEY |
| item_name | VARCHAR(100) NOT NULL |
| status | VARCHAR(20) NOT NULL |
| location | VARCHAR(100) NOT NULL |
| contact | VARCHAR(100) NOT NULL |
| created_at | TIMESTAMP DEFAULT CURRENT_TIMESTAMP |

You can also import `database.sql` through phpMyAdmin if you prefer to create the database manually.

## Project structure

```text
UniFind420/
├── index.php
├── database.sql
└── README.md
```

## Note
This is a classroom/demo project. Anyone who can access the board can view posted contact details and resolve listings. A real campus deployment should add student login and permissions.
