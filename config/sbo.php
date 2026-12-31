<?php

/*
|--------------------------------------------------------------------------
| SBO — Survei Budaya Organisasi BPS 2026
|--------------------------------------------------------------------------
|
| Semua pegawai BPS Kota Batam mengisi satu kali. Blok I (identitas) diambil
| dari akun yang login; Blok II–IV di bawah ini sama dengan kuesioner resmi.
|
| Jawaban ANONIM: tabel `sbo_participants` hanya mencatat siapa yang sudah
| mengisi, tabel `sbo_responses` hanya berisi jawaban. Keduanya sengaja tidak
| punya penghubung. Lihat App\Services\SboSurvey.
|
*/

return [

    'edition' => '2026',

    'title' => 'Survei Budaya Organisasi BPS 2026',

    'unit_kerja' => 'BPS Kota Batam',

    /*
     | Hari terakhir pengisian ('YYYY-MM-DD', termasuk hari itu). Null = tetap
     | dibuka. Setelah ditutup, dashboard menghitung semua jawaban yang masuk.
     */
    'closes_at' => null,

    /*
     | Dashboard baru bertambah bila minimal sekian jawaban baru terkumpul,
     | supaya jawaban satu orang tidak bisa ditebak dengan membandingkan angka
     | sebelum dan sesudah ia mengisi.
     */
    'min_batch' => 5,

    /*
     | Peserta = semua nama di roster OMEGA (config/omega.php atau halaman
     | Susunan Tim), termasuk yang tidak tergabung di tim manapun.
     | `excluded`: ada di roster tetapi tidak ikut survei.
     | `additional`: ikut survei tetapi tidak ada di roster.
     */
    'excluded' => [
        'Eko Aprianto, SST, M.T.I.', // Tidak ada di daftar pegawai Desember 2026
    ],
    'additional' => [
        'Abdul Fatah',
    ],

    /*
     | Siapa yang boleh membuka dashboard (/sbo/results). Bukan semua admin.
     */
    'results_access' => [
        'yoselin.purba@bps.go.id',
        'putri.henessa@bps.go.id', // Superadmin RENTAK
    ],

    'scale' => [
        1 => 'Sangat Tidak Setuju',
        2 => 'Tidak Setuju',
        3 => 'Cenderung Tidak Setuju',
        4 => 'Cenderung Setuju',
        5 => 'Setuju',
        6 => 'Sangat Setuju',
    ],

    'blocks' => [
        'II' => [
            'title' => 'Perilaku dan Budaya Kerja Pegawai',
            'hint' => 'Perilaku dan budaya kerja pegawai di BPS Kota Batam.',
            'items' => [
                '2.1' => 'Di unit kerja saya, pegawai memiliki keleluasaan untuk mengambil langkah yang diperlukan guna memberikan pelayanan yang cepat, tepat, dan berorientasi pada kebutuhan pengguna layanan.',
                '2.2' => 'Di unit kerja saya, pegawai berinisiatif menciptakan suasana kerja yang saling menghargai, inklusif, dan kondusif.',
                '2.3' => 'Di unit kerja saya, pegawai memahami bagaimana pekerjaan mereka berkontribusi terhadap pencapaian tujuan organisasi.',
                '2.4' => 'Di unit kerja saya, pegawai menunjukkan komitmen yang tinggi dalam menyelesaikan tugas dan memenuhi tanggung jawabnya.',
                '2.5' => 'Di unit kerja saya, pegawai menjaga kerahasiaan informasi sesuai dengan ketentuan dan tanggung jawab yang diberikan.',
                '2.6' => 'Di unit kerja saya, pegawai memanfaatkan pengetahuan dan keterampilannya untuk mengembangkan cara kerja yang lebih efektif dan inovatif.',
                '2.7' => 'Di unit kerja saya, pegawai mampu beradaptasi dengan perubahan kebijakan, proses kerja, maupun teknologi.',
                '2.8' => 'Di unit kerja saya, pegawai terus berupaya mengembangkan cara kerja yang lebih efektif, efisien, dan inovatif.',
                '2.9' => 'Di unit kerja saya, pegawai berinisiatif melakukan perbaikan tanpa harus menunggu arahan.',
                '2.10' => 'Di unit kerja saya, pegawai proaktif mengusulkan ide atau cara kerja baru untuk meningkatkan kinerja unit kerja.',
                '2.11' => 'Di unit kerja saya, pegawai saling membantu ketika menghadapi kesulitan dalam pekerjaan.',
                '2.12' => 'Di unit kerja saya, pegawai saling menghargai kontribusi dan peran masing-masing dalam menyelesaikan pekerjaan.',
                '2.13' => 'Di unit kerja saya, pegawai memahami dan merespons kebutuhan pengguna layanan dan pemangku kepentingan.',
                '2.14' => 'Di unit kerja saya, pegawai saling berbagi pengetahuan dan pengalaman untuk mendukung keberhasilan bersama.',
                '2.15' => 'Di unit kerja saya, pegawai bekerja sama secara efektif dengan rekan kerja maupun unit kerja lain untuk mencapai tujuan bersama.',
                '2.16' => 'Di unit kerja saya, pegawai memberikan pelayanan secara responsif dan berorientasi pada penyelesaian permasalahan pengguna layanan.',
                '2.17' => 'Di unit kerja saya, pegawai menjaga kualitas dan akurasi data serta memastikan hasil pekerjaan dapat dipertanggungjawabkan.',
                '2.18' => 'Di unit kerja saya, pegawai selalu melakukan pemeriksaan kualitas sebelum hasil pekerjaan atau data disampaikan kepada pihak lain.',
                '2.19' => 'Di unit kerja saya, pegawai terus mengembangkan pengetahuan dan keterampilan untuk meningkatkan kualitas pekerjaan.',
                '2.20' => 'Di unit kerja saya, pegawai bekerja sama secara efektif untuk memastikan kualitas data dan proses kerja tetap terjaga dalam setiap pelaksanaan tugas.',
                '2.21' => 'Di unit kerja saya, pegawai memberikan layanan secara ramah, responsif, solutif, dan dapat diandalkan.',
                '2.22' => 'Di unit kerja saya, pegawai menggunakan sumber daya organisasi secara efektif dan bertanggung jawab.',
                '2.23' => 'Di unit kerja saya, pegawai menunjukkan profesionalisme dalam sikap, perilaku, dan pelaksanaan tugas sehari-hari.',
                '2.24' => 'Di unit kerja saya, pegawai senang berbagi pengetahuan dan mendukung rekan kerja untuk terus belajar dan berkembang.',
                '2.25' => 'Di unit kerja saya, pegawai menjalankan tugas dengan menjunjung tinggi nilai-nilai kebangsaan dan peraturan yang berlaku.',
            ],
        ],
        'III' => [
            'title' => 'Peran Pimpinan',
            'hint' => 'Peran pimpinan di unit kerja Anda.',
            'items' => [
                '3.1' => 'Pimpinan di unit kerja saya menjadi teladan dalam menerapkan budaya kerja yang diharapkan di BPS.',
                '3.2' => 'Pimpinan di unit kerja saya membangun hubungan kerja yang terbuka, saling menghargai, dan mendukung terciptanya lingkungan kerja yang kondusif.',
                '3.3' => 'Pimpinan di unit kerja saya menunjukkan komitmen dalam membangun budaya kerja organisasi melalui keteladanan, tindakan nyata, dan penerapannya secara konsisten dalam pelaksanaan tugas sehari-hari.',
                '3.4' => 'Pimpinan di unit kerja saya mendorong pegawai untuk mengembangkan cara kerja yang inovatif.',
                '3.5' => 'Pimpinan di unit kerja saya mendorong pertukaran informasi, pengetahuan, dan pengalaman antarpegawai maupun antarunit kerja untuk meningkatkan kualitas pelaksanaan tugas.',
                '3.6' => 'Pimpinan di unit kerja saya mendorong pegawai untuk memberikan layanan dan hasil kerja yang berkualitas kepada pengguna layanan dan pemangku kepentingan.',
                '3.7' => 'Pimpinan di unit kerja saya memberikan umpan balik yang membantu pegawai meningkatkan kinerja dan menerapkan budaya kerja organisasi.',
                '3.8' => 'Pimpinan di unit kerja saya memberikan apresiasi kepada pegawai yang menunjukkan kinerja dan perilaku kerja yang mencerminkan budaya organisasi BPS.',
                '3.9' => 'Pimpinan di unit kerja saya memberikan coaching untuk membantu pegawai mengembangkan kompetensi dan meningkatkan kinerja.',
                '3.10' => 'Pimpinan di unit kerja saya memberikan mentoring untuk mendukung pengembangan kompetensi dan karier pegawai.',
                '3.11' => 'Pimpinan di unit kerja saya melibatkan pegawai dalam pembahasan dan pengambilan keputusan yang berkaitan dengan pelaksanaan pekerjaan.',
                '3.12' => 'Pimpinan di unit kerja saya membangun komunikasi, koordinasi, dan kolaborasi yang efektif di dalam maupun antarunit kerja.',
            ],
        ],
        'IV' => [
            'title' => 'Sistem dan Lingkungan Organisasi',
            'hint' => 'Sistem dan lingkungan organisasi di unit kerja Anda.',
            'items' => [
                '4.1' => 'Di unit kerja saya, visi, misi, arah, dan prioritas organisasi, sebagaimana tercantum dalam Renstra BPS, dipahami dan digunakan sebagai pedoman dalam melaksanakan pekerjaan.',
                '4.2' => 'Di unit kerja saya, komunikasi berlangsung terbuka dan saling menghargai, sehingga mendukung koordinasi internal maupun lintas unit yang efektif untuk menyelesaikan pekerjaan.',
                '4.3' => 'Di unit kerja saya, pegawai dilibatkan dalam penyusunan dan pencapaian target kinerja serta pelaporan akuntabilitas sesuai dengan peran dan tanggung jawabnya.',
                '4.4' => 'Di unit kerja saya, pelaksanaan pekerjaan didukung oleh SOP dan prosedur kerja yang jelas serta dipatuhi secara konsisten.',
                '4.5' => 'Di instansi saya, perencanaan kegiatan di tingkat pusat dikoordinasikan dengan baik antarunit kerja agar pelaksanaannya di daerah selaras dan tidak menimbulkan tumpang tindih pekerjaan.',
                '4.6' => 'Di unit kerja saya, saran dan masukan dari pegawai dihargai serta dipertimbangkan dalam pengambilan keputusan atau perbaikan pekerjaan.',
                '4.7' => 'Di unit kerja saya, pegawai didorong untuk mencoba pendekatan baru dalam menyelesaikan pekerjaan meskipun terdapat risiko yang dapat dikelola.',
                '4.8' => 'Di unit kerja saya, masukan dari pengguna layanan dan hasil evaluasi dimanfaatkan untuk meningkatkan kualitas data, layanan, dan proses kerja secara berkelanjutan.',
                '4.9' => 'Di unit kerja saya, teknologi dan cara kerja yang lebih efektif dimanfaatkan untuk meningkatkan produktivitas dan kualitas hasil kerja.',
                '4.10' => 'Di unit kerja saya, pelanggaran terhadap ketentuan organisasi ditindaklanjuti secara adil dan konsisten.',
                '4.11' => 'Di unit kerja saya, pegawai memperoleh kesempatan untuk mengembangkan kompetensi sesuai dengan kebutuhan pekerjaan.',
                '4.12' => 'Di unit kerja saya, pencapaian target pekerjaan dipantau dan dievaluasi secara berkala sebagai dasar untuk meningkatkan kinerja.',
                '4.13' => 'Di unit kerja saya, visi organisasi memberikan motivasi bagi pegawai untuk memberikan kinerja terbaik.',
            ],
        ],
    ],

];
