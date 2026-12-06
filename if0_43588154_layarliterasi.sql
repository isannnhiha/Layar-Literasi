-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: sql210.infinityfree.com
-- Waktu pembuatan: 06 Des 2026 pada 14.46
-- Versi server: 11.8.10-MariaDB
-- Versi PHP: 8.4.28

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Basis data: `if0_43588154_layarliterasi`
--

-- --------------------------------------------------------

--
-- Struktur dari tabel `bookmarks`
--

CREATE TABLE `bookmarks` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `page_number` int(11) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Struktur dari tabel `books`
--

CREATE TABLE `books` (
  `id` int(11) NOT NULL,
  `category_id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `author` varchar(150) NOT NULL,
  `publisher` varchar(150) NOT NULL,
  `publication_year` int(11) NOT NULL,
  `isbn` varchar(30) DEFAULT NULL,
  `pages` int(11) NOT NULL DEFAULT 100,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT 'default-book.png',
  `pdf_file` varchar(255) DEFAULT NULL,
  `membership_tier` varchar(20) NOT NULL DEFAULT 'reguler',
  `views_count` int(11) NOT NULL DEFAULT 0,
  `rating` decimal(2,1) NOT NULL DEFAULT 4.8,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `format` varchar(30) NOT NULL DEFAULT 'PDF',
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `pdf_url` varchar(500) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data untuk tabel `books`
--

INSERT INTO `books` (`id`, `category_id`, `title`, `slug`, `author`, `publisher`, `publication_year`, `isbn`, `pages`, `description`, `cover_image`, `pdf_file`, `membership_tier`, `views_count`, `rating`, `is_featured`, `created_at`, `updated_at`, `format`, `status`, `pdf_url`) VALUES
(12, 3, 'Mencari Jati Diri (Looking for Alibrandi)', 'mencari-jati-diri-looking-for-alibrandi-250', 'Melina Marchetta', 'PT Gramedia Pustaka Utama', 2018, '978-602-038-392-7', 360, 'Mengisahkan Josephine \"Josie\" Alibrandi, remaja 17 tahun keturunan Italia di Australia yang berjuang menemukan identitas dirinya di tahun terakhir sekolah menengah', 'cover_20261206_215025_28ebd3c5.jpg', 'ebook_20261206_215025_0b949b59.pdf', 'reguler', 24, 5.0, 0, '2026-12-06 14:46:29', '2026-12-06 18:56:05', 'PDF', 'active', NULL);

-- --------------------------------------------------------

--
-- Struktur dari tabel `book_reviews`
--

CREATE TABLE `book_reviews` (
  `id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `reviewer_name` varchar(100) NOT NULL,
  `rating` tinyint(4) NOT NULL,
  `comment` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data untuk tabel `book_reviews`
--

INSERT INTO `book_reviews` (`id`, `book_id`, `user_id`, `reviewer_name`, `rating`, `comment`, `created_at`) VALUES
(1, 11, 5, 'Aldiyan Desta', 5, 'BAGUS', '2026-11-30 16:01:02'),
(3, 8, NULL, 'dongker garis keras', 3, 'bagus', '2026-12-02 10:35:46'),
(4, 12, 10, 'haji  burhan', 5, 'mengesankan', '2026-12-06 07:59:46');

-- --------------------------------------------------------

--
-- Struktur dari tabel `borrowings`
--

CREATE TABLE `borrowings` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `borrow_code` varchar(30) NOT NULL,
  `borrow_date` date NOT NULL,
  `due_date` date NOT NULL,
  `return_date` date DEFAULT NULL,
  `status` enum('borrowed','returned','overdue') NOT NULL DEFAULT 'borrowed',
  `fine_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Struktur dari tabel `categories`
--

CREATE TABLE `categories` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `slug` varchar(100) NOT NULL,
  `icon` varchar(50) DEFAULT 'bi-book',
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data untuk tabel `categories`
--

INSERT INTO `categories` (`id`, `name`, `slug`, `icon`, `description`, `created_at`) VALUES
(1, 'Teknologi & Coding', 'teknologi-coding', 'bi-laptop', 'Buku pemrograman, rekayasa perangkat lunak, AI, dan sistem informasi.', '2026-11-23 20:48:33'),
(2, 'Bisnis', 'bisnis', 'bi-graph-up-arrow', 'Strategi bisnis', '2026-11-23 20:48:33'),
(3, 'Fiksi & Sastra', 'fiksi-sastra', 'bi-book-half', 'Novel, antologi puisi, cerita pendek, dan karya sastra klasik maupun modern.', '2026-11-23 20:48:33'),
(4, 'Pengembangan Diri', 'pengembangan-diri', 'bi-lightbulb', 'Motivasi, produktivitas, psikologi praktis, dan kebiasaan positif.', '2026-11-23 20:48:33'),
(5, 'Sains & Alam', 'sains-alam', 'bi-compass', 'Fisika, biologi, astronomi, dan wawasan penjelajahan alam semesta.', '2026-11-23 20:48:33'),
(6, 'Sejarah & Budaya', 'sejarah-budaya', 'bi-bank', 'Peradaban dunia, sejarah nusantara, antropologi, dan warisan budaya.', '2026-11-23 20:48:33'),
(7, 'Gaming', 'gaming', 'bi-headset', 'Buku ini khusus Untuk para peminat game', '2026-11-23 21:08:02'),
(8, 'Keuangan', 'keuangan', 'bi bi-cash', 'Membahas topik pengelolaan dana, investasi', '2026-12-06 15:11:01');

-- --------------------------------------------------------

--
-- Struktur dari tabel `device_reset_logs`
--

CREATE TABLE `device_reset_logs` (
  `id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `reset_device_name` varchar(150) DEFAULT NULL,
  `reset_ip_address` varchar(45) DEFAULT NULL,
  `admin_ip_address` varchar(45) DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `reset_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Struktur dari tabel `favorites`
--

CREATE TABLE `favorites` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data untuk tabel `favorites`
--

INSERT INTO `favorites` (`id`, `user_id`, `book_id`, `created_at`) VALUES
(8, 10, 12, '2026-12-06 15:56:13');

-- --------------------------------------------------------

--
-- Struktur dari tabel `memberships`
--

CREATE TABLE `memberships` (
  `id` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `slug` varchar(50) NOT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `duration_days` int(11) NOT NULL DEFAULT 30,
  `max_borrow_days` int(11) NOT NULL DEFAULT 3,
  `max_borrow_count` int(11) NOT NULL DEFAULT 2,
  `can_read_premium` tinyint(1) NOT NULL DEFAULT 0,
  `badge_color` varchar(20) NOT NULL DEFAULT 'secondary',
  `description` text DEFAULT NULL,
  `features` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data untuk tabel `memberships`
--

INSERT INTO `memberships` (`id`, `name`, `slug`, `price`, `duration_days`, `max_borrow_days`, `max_borrow_count`, `can_read_premium`, `badge_color`, `description`, `features`, `created_at`) VALUES
(1, 'REGULER', 'free', 0.00, 365, 3, 2, 0, 'secondary', 'Paket dasar gratis untuk membaca buku-buku katalog terbuka.', '[\"Akses buku kategori Reguler\",\"Baca online terbatas\"]', '2026-11-23 20:48:33'),
(3, 'VIP', 'vip', 30000.00, 30, 14, 10, 1, 'warning', 'Akses penuh tanpa batas ke seluruh koleksi eksklusif perpustakaan.', '[\"Akses SEMUA buku termasuk VIP\",\"Baca online tanpa batas\",\"Fitur resume membaca otomatis\"]', '2026-11-23 20:48:33');

-- --------------------------------------------------------

--
-- Struktur dari tabel `payments`
--

CREATE TABLE `payments` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `membership_id` int(11) NOT NULL,
  `order_id` varchar(50) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `payment_method` varchar(50) NOT NULL,
  `status` enum('pending','success','failed') NOT NULL DEFAULT 'pending',
  `proof_image` varchar(255) DEFAULT NULL,
  `payment_date` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `membership_tier` varchar(30) NOT NULL DEFAULT 'vip',
  `notes` varchar(255) DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Struktur dari tabel `reading_progress`
--

CREATE TABLE `reading_progress` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `current_page` int(11) NOT NULL DEFAULT 1,
  `total_pages` int(11) NOT NULL DEFAULT 1,
  `percentage` decimal(5,2) NOT NULL DEFAULT 0.00,
  `last_read_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data untuk tabel `reading_progress`
--

INSERT INTO `reading_progress` (`id`, `user_id`, `book_id`, `current_page`, `total_pages`, `percentage`, `last_read_at`) VALUES
(848, 10, 12, 6, 364, 1.65, '2026-12-06 17:38:34');

-- --------------------------------------------------------

--
-- Struktur dari tabel `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `email` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','member') NOT NULL DEFAULT 'member',
  `avatar` varchar(255) DEFAULT 'default-avatar.png',
  `phone` varchar(20) DEFAULT NULL,
  `membership_id` int(11) DEFAULT 1,
  `membership_expires_at` date DEFAULT NULL,
  `status` enum('active','inactive','suspended') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `membership_tier` varchar(20) NOT NULL DEFAULT 'free',
  `reset_otp` varchar(10) DEFAULT NULL,
  `reset_otp_expires` datetime DEFAULT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `email_verify_otp` varchar(10) DEFAULT NULL,
  `email_verify_expires` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data untuk tabel `users`
--

INSERT INTO `users` (`id`, `name`, `email`, `password`, `role`, `avatar`, `phone`, `membership_id`, `membership_expires_at`, `status`, `created_at`, `updated_at`, `membership_tier`, `reset_otp`, `reset_otp_expires`, `email_verified_at`, `email_verify_otp`, `email_verify_expires`) VALUES
(1, 'Administrator Perpustakaan', 'admin@layarliterasi.id', '$2y$10$YIZCfv/odUrepmfam/Mysewt2hrM3Nd0XRCx8eERSXdkxQfbokVgS', 'admin', 'admin-avatar.png', '081234567890', NULL, '2026-12-24', 'active', '2026-11-23 20:48:33', '2026-11-23 21:19:48', 'free', NULL, NULL, NULL, NULL, NULL),
(5, 'Aldiyan Desta', 'ramadhandesta25@gmail.com', '$2y$10$mrEiy0AGfOi7Et3ssAoNoeNwP7WnsAn16.3rYjRw9hib1RkGrmZCq', 'member', 'avatar_5_1795628541.jpeg', '6282136690857', 1, NULL, 'active', '2026-11-23 20:51:05', '2026-12-02 00:26:05', 'free', '241026', '2026-11-25 23:53:23', NULL, NULL, NULL),
(6, 'sueb', 'ikhsangusti5@gmail.com', '$2y$12$Ben5zc/ulzLBeOzPuJ58E.W.hbqWP3wBTCCCZ8Mwg.QP9A8ngvt12', 'member', 'default-avatar.png', '081345123456', 1, NULL, 'active', '2026-12-01 23:48:12', '2026-12-02 00:08:41', 'free', NULL, NULL, '2026-12-01 16:08:41', NULL, NULL),
(8, 'Christian Siahan', 'aale02602@gmail.com', '$2y$12$6KD2UocuvFFdmoHB1d9TLuLA6lulIv6.htIYpikJ7/rzWRJKhj98G', 'member', 'default-avatar.png', '', 1, NULL, 'active', '2026-12-02 03:53:40', '2026-12-02 03:54:27', 'free', NULL, NULL, '2026-12-01 19:54:27', NULL, NULL),
(9, 'Selaras Semesta', 'abdullahfaza852@gmail.com', '$2y$12$deAcAbgmUqiCfkJm9kXa4O87bU3202aamKECDgkpOHrVr9Nrcr2aa', 'member', 'default-avatar.png', '', 1, NULL, 'active', '2026-12-02 07:28:23', '2026-12-02 07:29:01', 'free', NULL, NULL, '2026-12-01 23:29:01', NULL, NULL),
(10, 'haji  burhan', 'ikhsangusti1@gmail.com', '$2y$12$xsP0WhHf7BpVJ7PGnU9IqOlOSzwaec8ZdEIux5F.60VTSSFQ4uLBe', 'member', 'default-avatar.png', '6289502047348', 1, NULL, 'active', '2026-12-02 13:52:20', '2026-12-06 16:31:15', 'free', NULL, NULL, '2026-12-02 05:52:51', NULL, NULL),
(11, 'Rachma Vira Hanifia', 'virahnf23@gmail.com', '$2y$12$v4fKfNvUtMUoehA5tRk5c.6YDxsK2TwcoE/kr63espGCm1f.C9k06', 'member', 'default-avatar.png', '085866196851', 1, NULL, 'active', '2026-12-04 12:22:32', '2026-12-04 12:22:52', 'free', NULL, NULL, '2026-12-04 04:22:52', NULL, NULL);

-- --------------------------------------------------------

--
-- Struktur dari tabel `user_devices`
--

CREATE TABLE `user_devices` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `device_token_hash` char(64) NOT NULL,
  `device_name` varchar(150) NOT NULL DEFAULT 'Perangkat Tidak Dikenal',
  `ip_address` varchar(45) NOT NULL DEFAULT '0.0.0.0',
  `user_agent` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_activity` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data untuk tabel `user_devices`
--

INSERT INTO `user_devices` (`id`, `user_id`, `device_token_hash`, `device_name`, `ip_address`, `user_agent`, `created_at`, `last_activity`, `expires_at`) VALUES
(4, 1, '7243bc1aab4a11c7b98870e5acaa5416cf3eca1954ecce1dfe0f58953d4044a2', 'Google Chrome · Windows 10/11', '103.181.254.194', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36', '2026-12-07 00:45:11', '2026-12-07 02:42:50', '2026-12-14 02:42:50'),
(5, 10, '2c477b15ab641ba56554fdcc906080d530001f1865dc13a0140935d66ce3e110', 'Google Chrome · Android', '103.181.254.194', 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Mobile Safari/537.36', '2026-12-07 02:05:55', '2026-12-07 02:29:09', '2026-12-14 02:29:09');

--
-- Indeks untuk tabel yang dibuang
--

--
-- Indeks untuk tabel `bookmarks`
--
ALTER TABLE `bookmarks`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `book_id` (`book_id`);

--
-- Indeks untuk tabel `books`
--
ALTER TABLE `books`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `slug` (`slug`),
  ADD KEY `category_id` (`category_id`);

--
-- Indeks untuk tabel `book_reviews`
--
ALTER TABLE `book_reviews`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_book_id` (`book_id`);

--
-- Indeks untuk tabel `borrowings`
--
ALTER TABLE `borrowings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `borrow_code` (`borrow_code`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `book_id` (`book_id`);

--
-- Indeks untuk tabel `categories`
--
ALTER TABLE `categories`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `slug` (`slug`);

--
-- Indeks untuk tabel `device_reset_logs`
--
ALTER TABLE `device_reset_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_device_reset_admin_id` (`admin_id`),
  ADD KEY `idx_device_reset_user_id` (`user_id`),
  ADD KEY `idx_device_reset_at` (`reset_at`);

--
-- Indeks untuk tabel `favorites`
--
ALTER TABLE `favorites`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_book_fav` (`user_id`,`book_id`),
  ADD KEY `book_id` (`book_id`);

--
-- Indeks untuk tabel `memberships`
--
ALTER TABLE `memberships`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `slug` (`slug`);

--
-- Indeks untuk tabel `payments`
--
ALTER TABLE `payments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_id` (`order_id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `membership_id` (`membership_id`);

--
-- Indeks untuk tabel `reading_progress`
--
ALTER TABLE `reading_progress`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_book_progress` (`user_id`,`book_id`),
  ADD KEY `book_id` (`book_id`);

--
-- Indeks untuk tabel `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`),
  ADD KEY `membership_id` (`membership_id`);

--
-- Indeks untuk tabel `user_devices`
--
ALTER TABLE `user_devices`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_user_devices_user_id` (`user_id`),
  ADD UNIQUE KEY `uniq_user_devices_token_hash` (`device_token_hash`),
  ADD KEY `idx_user_devices_expires_at` (`expires_at`);

--
-- AUTO_INCREMENT untuk tabel yang dibuang
--

--
-- AUTO_INCREMENT untuk tabel `bookmarks`
--
ALTER TABLE `bookmarks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT untuk tabel `books`
--
ALTER TABLE `books`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT untuk tabel `book_reviews`
--
ALTER TABLE `book_reviews`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT untuk tabel `borrowings`
--
ALTER TABLE `borrowings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT untuk tabel `categories`
--
ALTER TABLE `categories`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT untuk tabel `device_reset_logs`
--
ALTER TABLE `device_reset_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT untuk tabel `favorites`
--
ALTER TABLE `favorites`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT untuk tabel `memberships`
--
ALTER TABLE `memberships`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT untuk tabel `payments`
--
ALTER TABLE `payments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=25;

--
-- AUTO_INCREMENT untuk tabel `reading_progress`
--
ALTER TABLE `reading_progress`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=854;

--
-- AUTO_INCREMENT untuk tabel `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT untuk tabel `user_devices`
--
ALTER TABLE `user_devices`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- Ketidakleluasaan untuk tabel pelimpahan (Dumped Tables)
--

--
-- Ketidakleluasaan untuk tabel `bookmarks`
--
ALTER TABLE `bookmarks`
  ADD CONSTRAINT `bookmarks_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `bookmarks_ibfk_2` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE;

--
-- Ketidakleluasaan untuk tabel `books`
--
ALTER TABLE `books`
  ADD CONSTRAINT `books_ibfk_1` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`);

--
-- Ketidakleluasaan untuk tabel `borrowings`
--
ALTER TABLE `borrowings`
  ADD CONSTRAINT `borrowings_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `borrowings_ibfk_2` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE;

--
-- Ketidakleluasaan untuk tabel `device_reset_logs`
--
ALTER TABLE `device_reset_logs`
  ADD CONSTRAINT `fk_device_reset_admin` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_device_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Ketidakleluasaan untuk tabel `favorites`
--
ALTER TABLE `favorites`
  ADD CONSTRAINT `favorites_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `favorites_ibfk_2` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE;

--
-- Ketidakleluasaan untuk tabel `payments`
--
ALTER TABLE `payments`
  ADD CONSTRAINT `payments_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `payments_ibfk_2` FOREIGN KEY (`membership_id`) REFERENCES `memberships` (`id`) ON DELETE CASCADE;

--
-- Ketidakleluasaan untuk tabel `reading_progress`
--
ALTER TABLE `reading_progress`
  ADD CONSTRAINT `reading_progress_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `reading_progress_ibfk_2` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE;

--
-- Ketidakleluasaan untuk tabel `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `users_ibfk_1` FOREIGN KEY (`membership_id`) REFERENCES `memberships` (`id`) ON DELETE SET NULL;

--
-- Ketidakleluasaan untuk tabel `user_devices`
--
ALTER TABLE `user_devices`
  ADD CONSTRAINT `fk_user_devices_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
