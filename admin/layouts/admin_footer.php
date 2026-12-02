<?php
?>

        </main>

    </div>

</div>

<!-- JavaScript Layout -->
<script
    src="../assets/js/admin_layouts.js?v=1"
    defer>
</script>

<!-- JavaScript Khusus Halaman -->
<?php if (!empty($pageJs)): ?>

    <script
        src="../assets/js/<?= h(basename((string) $pageJs)) ?>?v=1"
        defer>
    </script>

<?php endif; ?>

</body>
</html>