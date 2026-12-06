/**
- Layar Literasi - Main Client JavaScript
 */

document.addEventListener('DOMContentLoaded', () => {
    const baseUrl = document.querySelector('meta[name="base-url"]')?.getAttribute('content') || '';
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    // Initialize tooltips
    const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));

    // AJAX Favorite Toggle - Unified for all button types
    document.querySelectorAll('.btn-fav-toggle, .btn-fav-toggle-text').forEach(button => {
        button.addEventListener('click', async (e) => {
            e.preventDefault();
            e.stopPropagation();

            const bookId = button.getAttribute('data-book-id');
            if (!bookId) return;

            const isTextBtn = button.classList.contains('btn-fav-toggle-text');
            
            try {
                const response = await fetch(`${baseUrl}/api/toggle-favorite.php`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ book_id: bookId })
                });

                const data = await response.json();

                if (data.session_replaced) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Sesi Diakhiri Otomatis',
                        text: data.message || 'Anda telah logout secara otomatis karena akun Anda digunakan untuk login pada perangkat lain.',
                        confirmButtonText: 'Masuk Kembali',
                        confirmButtonColor: '#f97316'
                    }).then(() => {
                        window.location.href = data.redirect || `${baseUrl}/login.php?session_status=replaced`;
                    });
                    return;
                }

                if (data.need_login) {
                    Swal.fire({
                        icon: 'info',
                        title: 'Perlu Masuk Akun',
                        text: 'Silakan login terlebih dahulu untuk menyimpan buku ke favorit.',
                        confirmButtonText: 'Masuk Sekarang',
                        confirmButtonColor: '#f97316',
                        showCancelButton: true,
                        cancelButtonText: 'Nanti'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = `${baseUrl}/login.php?redirect=${encodeURIComponent(window.location.href)}`;
                        }
                    });
                    return;
                }

                if (data.success) {
                    if (data.action === 'added') {
                        button.classList.add('active');
                        button.classList.add('added'); // trigger heart beat animation
                        setTimeout(() => button.classList.remove('added'), 500);
                        
                        if (isTextBtn) {
                            button.innerHTML = '<i class="bi bi-heart-fill"></i><span>Tersimpan di Favorit</span>';
                        } else {
                            button.innerHTML = '<i class="bi bi-heart-fill"></i>';
                        }
                        
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'success',
                            title: 'Buku ditambahkan ke Favorit! ❤️',
                            showConfirmButton: false,
                            timer: 2000
                        });
                    } else {
                        button.classList.remove('active');
                        
                        if (isTextBtn) {
                            button.innerHTML = '<i class="bi bi-heart"></i><span>Tambah ke Favorit</span>';
                        } else {
                            button.innerHTML = '<i class="bi bi-heart"></i>';
                        }
                        
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'info',
                            title: 'Dihapus dari Favorit',
                            showConfirmButton: false,
                            timer: 2000
                        });

                        // If on favorites page, remove card smoothly
                        const favCardCol = button.closest('.favorite-card-col');
                        if (favCardCol) {
                            favCardCol.style.transition = 'all 0.3s ease';
                            favCardCol.style.opacity = '0';
                            favCardCol.style.transform = 'scale(0.85)';
                            setTimeout(() => {
                                favCardCol.remove();
                                const remaining = document.querySelectorAll('.favorite-card-col');
                                if (remaining.length === 0) {
                                    location.reload();
                                }
                            }, 300);
                        }
                    }
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal',
                        text: data.message || 'Terjadi kesalahan sistem.'
                    });
                }
            } catch (err) {
                console.error(err);
                Swal.fire({
                    icon: 'error',
                    title: 'Kesalahan Jaringan',
                    text: 'Tidak dapat menghubungi server.'
                });
            }
        });
    });

    // Delete confirmation helper
    document.querySelectorAll('.btn-confirm-delete').forEach(button => {
        button.addEventListener('click', (e) => {
            e.preventDefault();
            const form = button.closest('form');
            const itemName = button.getAttribute('data-name') || 'data ini';

            Swal.fire({
                title: 'Apakah Anda yakin?',
                text: `Hapus ${itemName}? Tindakan ini tidak dapat dibatalkan!`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Hapus!',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    if (form) form.submit();
                    else if (button.getAttribute('href')) window.location.href = button.getAttribute('href');
                }
            });
        });
    });

    // Navbar Pill Active State untuk Kategori (catalog.php#kategori) & Tentang (index.php#tentang)
    const navLinks = Array.from(document.querySelectorAll('.nav-pill-group .nav-pill-link'));
    if (navLinks.length > 0) {
        const getFileName = (pathname) => {
            const clean = pathname.replace(/\/$/, '');
            const last = clean.split('/').pop();
            return (!last || !last.includes('.')) ? 'index.php' : last.toLowerCase();
        };

        const currentFile = getFileName(window.location.pathname);

        const parsedLinks = navLinks.map((link) => {
            const rawHref = link.getAttribute('href') || '';
            const hashIndex = rawHref.indexOf('#');
            const hash = hashIndex !== -1 ? rawHref.slice(hashIndex) : '';
            const pathPart = hashIndex !== -1 ? rawHref.slice(0, hashIndex) : rawHref;
            const url = new URL(pathPart || window.location.pathname, window.location.origin);

            return {
                link,
                file: getFileName(url.pathname),
                hash,
                target: hash.length > 1 ? document.querySelector(hash) : null
            };
        });

        const setActivePill = (activeLink) => {
            if (!activeLink) return;
            navLinks.forEach((item) => item.classList.remove('active'));
            activeLink.classList.add('active');
        };

        let isManualLock = false;
        let lockTimer = null;
        const lockScrollSpy = (ms = 1100) => {
            isManualLock = true;
            clearTimeout(lockTimer);
            lockTimer = setTimeout(() => {
                isManualLock = false;
            }, ms);
        };

        const syncByHash = () => {
            if (!window.location.hash) return false;
            const matched = parsedLinks.find(
                (item) => item.file === currentFile && item.hash === window.location.hash
            );
            if (matched) {
                setActivePill(matched.link);
                lockScrollSpy(1200);
                return true;
            }
            return false;
        };

        // Nyalakan otomatis saat halaman dibuka dengan #tentang atau #kategori
        syncByHash();
        window.addEventListener('hashchange', syncByHash);

        parsedLinks.forEach((item) => {
            item.link.addEventListener('click', () => {
                if (item.file === currentFile) {
                    setActivePill(item.link);
                    lockScrollSpy(1100);
                }
            });
        });

        // Scroll-Spy untuk section anchor di halaman yang sama (termasuk #tentang di footer)
        const samePageSections = parsedLinks.filter((item) => item.file === currentFile && item.hash && item.target);
        const basePageLink = parsedLinks.find((item) => item.file === currentFile && !item.hash)?.link;

        if (samePageSections.length > 0 && basePageLink) {
            const updateActiveOnScroll = () => {
                if (isManualLock) return;

                const isAtBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 40;
                let activeSectionLink = null;

                samePageSections.forEach(({ link, target }) => {
                    const rect = target.getBoundingClientRect();
                    if (rect.top <= window.innerHeight * 0.78) {
                        activeSectionLink = link;
                    }
                });

                if (isAtBottom) {
                    activeSectionLink = samePageSections[samePageSections.length - 1].link;
                }

                if (activeSectionLink) {
                    setActivePill(activeSectionLink);
                } else {
                    setActivePill(basePageLink);
                }
            };

            window.addEventListener('scroll', updateActiveOnScroll, { passive: true });
        }
    }
});