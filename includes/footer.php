    </main><!-- /.main-content -->
</div><!-- /.main-wrapper -->

<div id="modal-overlay" class="modal-overlay" onclick="closeModal()"></div>
<div id="modal" class="modal">
    <button class="modal-close" onclick="closeModal()">&times;</button>
    <div id="modal-body"></div>
</div>

<div id="toast" class="toast"></div>

<script src="assets/js/app.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/app.js') ?>"></script>
</body>
</html>
