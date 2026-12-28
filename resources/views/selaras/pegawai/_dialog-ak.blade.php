<dialog class="sl-dialog" id="dlg-ak">
    <form method="POST" class="sl-form" id="form-ak">
        @csrf @method('PATCH')
        <div><h2>Ubah angka kredit</h2><p class="sl-sub" id="ak-nama"></p></div>
        <div class="sl-grid sl-2">
            <div><label class="rk-label" for="ak-nilai">Angka kredit kumulatif</label><input class="rk-input" type="number" step="0.001" min="0" id="ak-nilai" name="angka_kredit" required></div>
            <div><label class="rk-label" for="ak-per">Sampai bulan</label><input class="rk-input" type="month" id="ak-per" name="ak_per" required></div>
        </div>
        <div class="sl-dialog-foot"><button type="button" class="rk-btn rk-btn-ghost" data-tutup>Batal</button><button class="rk-btn rk-btn-primary">Simpan</button></div>
    </form>
</dialog>
<script>
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ak]');
    if (!b) return;
    document.getElementById('form-ak').action = b.dataset.ak;
    document.getElementById('ak-nama').textContent = b.dataset.nama;
    document.getElementById('ak-nilai').value = b.dataset.nilai;
    document.getElementById('ak-per').value = b.dataset.per;
    document.getElementById('dlg-ak').showModal();
});
</script>
