/* =========================================
   ADMIN LAYOUT JAVASCRIPT
   PERPUSTAKAAN SMPN 1 TRANGKIL
   ========================================= */

(() => {

    const sidebar = document.getElementById('adminSidebar');

    const toggle = document.getElementById('sidebarToggle');

    const overlay = document.getElementById('sidebarOverlay');

    // Memastikan elemen tersedia
    if (!sidebar || !toggle || !overlay) {
        return;
    }

    // Membuka sidebar
    function openSidebar() {

        sidebar.classList.add('is-open');

        overlay.classList.add('is-visible');

        document.body.classList.add('sidebar-open');

        toggle.setAttribute('aria-expanded', 'true');

        toggle.setAttribute('aria-label', 'Tutup navigasi');

        overlay.setAttribute('aria-hidden', 'false');

    }

    // Menutup sidebar
    function closeSidebar() {

        sidebar.classList.remove('is-open');

        overlay.classList.remove('is-visible');

        document.body.classList.remove('sidebar-open');

        toggle.setAttribute('aria-expanded', 'false');

        toggle.setAttribute('aria-label', 'Buka navigasi');

        overlay.setAttribute('aria-hidden', 'true');

    }

    // Klik tombol hamburger
    toggle.addEventListener('click', () => {

        if (sidebar.classList.contains('is-open')) {

            closeSidebar();

        } else {

            openSidebar();

        }

    });

    // Klik overlay
    overlay.addEventListener('click', closeSidebar);

    // Tombol Escape
    document.addEventListener('keydown', (event) => {

        if (event.key === 'Escape') {

            closeSidebar();

        }

    });

    // Menutup sidebar setelah memilih menu
    sidebar.querySelectorAll('a').forEach((link) => {

        link.addEventListener('click', () => {

            if (
                window.matchMedia('(max-width: 760px)').matches
            ) {

                closeSidebar();

            }

        });

    });

    // Ketika ukuran layar berubah
    window.addEventListener('resize', () => {

        if (window.innerWidth > 760) {

            closeSidebar();

        }

    });

})();