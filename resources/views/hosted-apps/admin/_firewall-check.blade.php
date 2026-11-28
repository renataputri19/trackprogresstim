<script>
    // Firewall check, shared by the Database page and the app form. Sends the
    // kinds of calls a Supabase-style app makes (same shapes as SIMPATI's:
    // filters, saving free text, login, server functions) to
    // {app}/_db/cek-firewall, which reads and writes nothing and answers for
    // any app path. A call passed if RENTAK itself answered (X-Rentak-Db
    // header); anything else is a firewall's block page or a dropped connection.
    // haFirewallCheck(base) → Promise of [{label, ok, status}].
    window.haFirewallCheck = window.haFirewallCheck || (function () {
        var key = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJyb2xlIjoiYW5vbiJ9.cek-firewall';
        var probes = [
            { label: 'Membaca data (filter, urutan)', method: 'GET', path: '/rest/v1/pengaturan',
              query: { select: '*', kunci: 'like.desk:%', order: 'created_at.desc.nullslast', limit: '50' } },
            { label: 'Membaca data (beberapa nilai)', method: 'GET', path: '/rest/v1/pegawai',
              query: { select: 'id,nama,tim', id: 'in.(1,2,3)', aktif: 'is.true', tanggal: 'gte.2026-01-01' } },
            { label: 'Menyimpan data', method: 'POST', path: '/rest/v1/register', query: { columns: '"perihal","tanggal","link"', select: '*' },
              body: [{ perihal: "Permohonan data Susenas (revisi 2/2) untuk rapat Jum'at", tanggal: '2026-11-27', link: 'https://drive.google.com/file/d/1abc/view?usp=sharing' }] },
            { label: 'Mengubah data', method: 'PATCH', path: '/rest/v1/register', query: { id: 'eq.5', select: '*' },
              body: { status: 'selesai', catatan: 'Sudah dicek; diteruskan ke PPK & bendahara <segera>.' } },
            { label: 'Menghapus data', method: 'DELETE', path: '/rest/v1/register', query: { id: 'eq.5' } },
            { label: 'Fungsi server (penomoran)', method: 'POST', path: '/rest/v1/rpc/ambil_nomor',
              body: { p_jenis: 'surat_keluar', p_tanggal: '2026-11-27', p_klasifikasi: 'KA.110', p_perihal: 'Undangan rapat' } },
            { label: 'Login', method: 'POST', path: '/auth/v1/token', query: { grant_type: 'password' },
              body: { email: 'pegawai@bps.go.id', password: "Rahasia#2026'" } },
            { label: 'Teks berisi kata seperti "select … from"', method: 'POST', path: '/rest/v1/register', query: { select: '*' },
              body: [{ catatan: 'Mohon update data pegawai dari SIMPEG, lalu select yang aktif dan order by nama; jangan delete data lama.' }] },
        ];

        function send(base, p) {
            var url = base + p.path + (p.query ? '?' + new URLSearchParams(p.query).toString() : '');
            var headers = { apikey: key, Authorization: 'Bearer ' + key, Accept: 'application/json', 'x-client-info': 'supabase-js-web/2.45.4' };
            if (p.body) {
                headers['Content-Type'] = 'application/json';
                headers.Prefer = 'return=representation';
            }
            return fetch(url, { method: p.method, headers: headers, body: p.body ? JSON.stringify(p.body) : undefined, credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return { label: p.label, ok: r.status === 200 && r.headers.get('X-Rentak-Db') === '1', status: r.status }; })
                .catch(function () { return { label: p.label, ok: false, status: 0 }; });
        }

        return function (base) {
            return Promise.all(probes.map(function (p) { return send(base, p); }));
        };
    })();

    // The warning shown before moving an app to RENTAK when calls were blocked ('' if none).
    window.haFirewallWarning = function (results) {
        var bad = results.filter(function (r) { return !r.ok; });
        return bad.length
            ? 'PERHATIAN: firewall memblokir ' + bad.length + ' jenis panggilan database (' + bad.map(function (r) { return r.label; }).join(', ') + '). Pengguna bisa gagal memuat atau menyimpan data. Sebaiknya tambahkan pengecualian di firewall dulu (alamat yang berisi /_db/, lihat docs/DEPLOYMENT.md §4f).\n\n'
            : '';
    };
</script>
