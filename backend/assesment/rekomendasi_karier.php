
<?php

session_start();

require_once __DIR__ . "/../../config/database.php";

// ==========================================
// 1. VALIDASI LOGIN
// ==========================================

if (!isset($_SESSION["ID_User"])) {
    header("Location: ../login_form.php");
    exit;
}

$id_user = (int) $_SESSION["ID_User"];

$karier = [];
$error_message = null;

try {

    // ==========================================
    // 2. AMBIL ASSESSMENT TERBARU YANG SELESAI
    // ==========================================

    $stmt = $conn->prepare("
        SELECT a.ID_Assessment
        FROM T_Assessment a
        WHERE a.ID_User = :id_user
          AND a.Status = 'Completed'
          AND EXISTS (
              SELECT 1
              FROM T_Hasil_Assessment h
              WHERE h.ID_Assessment = a.ID_Assessment
          )
        ORDER BY a.ID_Assessment DESC
        LIMIT 1
    ");

    $stmt->execute([
        ":id_user" => $id_user
    ]);

    $assessment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$assessment) {
        throw new Exception(
            "Hasil assessment belum tersedia. Silakan selesaikan assessment terlebih dahulu."
        );
    }

    $id_assessment = (int) $assessment["ID_Assessment"];

    $_SESSION["ID_Assessment"] = $id_assessment;

    // ==========================================
    // 3. AMBIL SKOR SKILL PENGGUNA
    // ==========================================

    /*
       PENTING:
       Score pada T_Hasil_Assessment sudah berupa
       persentase skill 0 sampai 100 dari proses
       hitung_skor_otomatis.php.

       Karena itu, Score tidak boleh dinormalisasi
       kembali menggunakan skor maksimum.
    */

    $stmt = $conn->prepare("
        SELECT
            h.ID_Skill,
            MAX(h.Score) AS Score
        FROM T_Hasil_Assessment h
        WHERE h.ID_Assessment = :id_assessment
        GROUP BY h.ID_Skill
    ");

    $stmt->execute([
        ":id_assessment" => $id_assessment
    ]);

    $skor_skill = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $id_skill = (int) $row["ID_Skill"];

        $score = (float) $row["Score"];

        // Pastikan skor tetap pada rentang 0-100
        $score = max(0, min(100, $score));

        $skor_skill[$id_skill] = $score;
    }

    if (empty($skor_skill)) {
        throw new Exception(
            "Skor skill belum tersedia untuk assessment ini."
        );
    }

    // ==========================================
    // 4. AMBIL KEBUTUHAN SKILL SETIAP KARIER
    // ==========================================

    $stmt = $conn->prepare("
        SELECT
            k.ID_Karir,
            k.Nama_Karier,
            k.Bidang,
            k.Deskripsi,
            ks.ID_Skill,
            ks.Tingkat_Kebutuhan
        FROM T_Karir k
        INNER JOIN T_Karir_Skill ks
            ON ks.ID_Karir = k.ID_Karir
        ORDER BY k.Nama_Karier ASC
    ");

    $stmt->execute();

    $data_karier = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $id_karir = (int) $row["ID_Karir"];

        $id_skill = (int) $row["ID_Skill"];

        $tingkat_kebutuhan = max(
            0,
            (float) $row["Tingkat_Kebutuhan"]
        );

        // Lewati kebutuhan skill yang tidak memiliki bobot
        if ($tingkat_kebutuhan <= 0) {
            continue;
        }

        if (!isset($data_karier[$id_karir])) {

            $data_karier[$id_karir] = [
                "ID_Karir" => $id_karir,
                "Nama_Karier" => $row["Nama_Karier"],
                "Bidang" => $row["Bidang"],
                "Deskripsi" => $row["Deskripsi"],
                "Skor_Cocok" => 0,
                "Total_Kebutuhan" => 0
            ];
        }

        // ======================================
        // 5. AMBIL SKOR SKILL PENGGUNA
        // ======================================

        /*
           Jika skill tidak ada pada hasil assessment,
           skill tersebut dianggap belum dikuasai
           dan mendapatkan skor 0.
        */

        $persentase_skill = $skor_skill[$id_skill] ?? 0;

        $persentase_skill = max(
            0,
            min(100, (float) $persentase_skill)
        );

        // ======================================
        // 6. HITUNG MATCHING BERDASARKAN BOBOT
        // ======================================

        /*
           Rumus:
           (Skor Skill x Tingkat Kebutuhan)
           dibagi total Tingkat Kebutuhan.

           Skill dengan kebutuhan lebih tinggi
           memberikan pengaruh lebih besar.
        */

        $data_karier[$id_karir]["Skor_Cocok"] +=
            $persentase_skill * $tingkat_kebutuhan;

        $data_karier[$id_karir]["Total_Kebutuhan"] +=
            $tingkat_kebutuhan;
    }

    // ==========================================
    // 7. HITUNG PERSENTASE MATCHING KARIER
    // ==========================================

    foreach ($data_karier as $item) {

        if ($item["Total_Kebutuhan"] <= 0) {
            continue;
        }

        $match_score =
            $item["Skor_Cocok"] /
            $item["Total_Kebutuhan"];

        $item["Match_Score"] = round(
            max(0, min(100, $match_score)),
            2
        );

        $karier[] = $item;
    }

    if (empty($karier)) {
        throw new Exception(
            "Rekomendasi belum dapat dibuat. Pastikan data T_Karir dan T_Karir_Skill sudah tersedia."
        );
    }

    // ==========================================
    // 8. URUTKAN BERDASARKAN SKOR TERTINGGI
    // ==========================================

    usort($karier, function ($a, $b) {

        // Skor matching tertinggi berada di atas
        $hasil = $b["Match_Score"] <=> $a["Match_Score"];

        if ($hasil !== 0) {
            return $hasil;
        }

        // Jika skor sama, urutkan berdasarkan nama
        return strcmp(
            $a["Nama_Karier"],
            $b["Nama_Karier"]
        );
    });

    // ==========================================
    // 9. SIMPAN REKOMENDASI TERBARU
    // ==========================================

    $conn->beginTransaction();

    // Hapus rekomendasi lama untuk assessment ini
    $hapus = $conn->prepare("
        DELETE FROM T_Rekomendasi_Karier
        WHERE ID_Assessment = :id_assessment
    ");

    $hapus->execute([
        ":id_assessment" => $id_assessment
    ]);

    // Simpan seluruh rekomendasi berdasarkan ranking
    $insert = $conn->prepare("
        INSERT INTO T_Rekomendasi_Karier
        (
            ID_Assessment,
            ID_Karir,
            Match_Score,
            Ranking,
            Tanggal_Rekomendasi
        )
        VALUES
        (
            :id_assessment,
            :id_karir,
            :match_score,
            :ranking,
            CURDATE()
        )
    ");

    foreach ($karier as $index => $item) {

        $insert->execute([
            ":id_assessment" => $id_assessment,
            ":id_karir" => $item["ID_Karir"],
            ":match_score" => $item["Match_Score"],
            ":ranking" => $index + 1
        ]);
    }

    $conn->commit();

} catch (Throwable $e) {

    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log(
        "Rekomendasi karier Skillora gagal: " .
        $e->getMessage()
    );

    http_response_code(500);

    $error_message = $e->getMessage();
}

// ==========================================
// 10. FUNGSI HTML
// ==========================================

function h($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        "UTF-8"
    );
}

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Rekomendasi Karier | Skillora</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f3f7f6;
            color: #193b35;
            font-family: Arial, sans-serif;
        }

        .container {
            width: min(100% - 32px, 1050px);
            margin: 0 auto;
            padding: 38px 0;
        }

        .header {
            padding: 32px;
            margin-bottom: 28px;
            border-radius: 22px;
            background: linear-gradient(135deg, #145e50, #218b70);
            color: white;
        }

        .header .label {
            margin: 0 0 10px;
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            opacity: 0.85;
        }

        .header h1 {
            margin: 0 0 12px;
            font-size: clamp(27px, 4vw, 38px);
        }

        .header p {
            max-width: 680px;
            margin: 0;
            line-height: 1.7;
            color: #e1f4ed;
        }

        .info {
            margin: 0 0 22px;
            color: #64766f;
            line-height: 1.7;
        }

        .career-card {
            padding: 25px;
            margin-bottom: 18px;
            border: 1px solid #e2ebe7;
            border-radius: 18px;
            background: white;
            box-shadow: 0 5px 18px rgba(22, 65, 53, 0.04);
        }

        .career-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 18px;
        }

        .rank {
            color: #168064;
            font-size: 13px;
            font-weight: bold;
        }

        .career-card h2 {
            margin: 8px 0;
            font-size: 22px;
        }

        .field {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 20px;
            background: #e8f6ef;
            color: #176b53;
            font-size: 13px;
            font-weight: bold;
        }

        .description {
            color: #60716b;
            line-height: 1.8;
        }

        .score {
            flex-shrink: 0;
            min-width: 115px;
            padding: 12px;
            border-radius: 14px;
            background: #eff8f3;
            text-align: center;
        }

        .score strong {
            display: block;
            color: #147d5e;
            font-size: 24px;
        }

        .score span {
            color: #65766f;
            font-size: 12px;
        }

        .progress {
            height: 9px;
            margin-top: 18px;
            overflow: hidden;
            border-radius: 20px;
            background: #e7efeb;
        }

        .progress-fill {
            height: 100%;
            border-radius: inherit;
            background: #219574;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 28px;
        }

        .button {
            display: inline-block;
            padding: 13px 19px;
            border-radius: 10px;
            background: #167b61;
            color: white;
            text-decoration: none;
            font-weight: bold;
        }

        .button.secondary {
            background: #e2eee9;
            color: #185b49;
        }

        .error {
            padding: 20px;
            border-radius: 14px;
            background: #fff1ed;
            color: #a33e2f;
            line-height: 1.7;
        }

        @media (max-width: 600px) {

            .container {
                padding-top: 20px;
            }

            .header {
                padding: 24px;
            }

            .career-card {
                padding: 20px;
            }

            .career-top {
                flex-direction: column;
            }

            .score {
                width: 100%;
            }
        }

    </style>

</head>

<body>

<main class="container">

    <header class="header">

        <p class="label">
            Skillora Career Match
        </p>

        <h1>
            Rekomendasi Karier Kamu
        </h1>

        <p>
            Temukan pilihan karier yang paling sesuai
            dengan hasil assessment dan kecocokan skill kamu.
        </p>

    </header>

    <?php if ($error_message !== null): ?>

        <div class="error">
            <?= h($error_message); ?>
        </div>

    <?php elseif (!empty($karier)): ?>

        <p class="info">
            Berikut adalah urutan karier berdasarkan
            persentase kecocokan skill dari hasil assessment
            terbaru kamu. Persentase dihitung berdasarkan
            skor skill dan tingkat kebutuhan skill setiap karier.
        </p>

        <?php foreach ($karier as $index => $item): ?>

            <article class="career-card">

                <div class="career-top">

                    <div>

                        <div class="rank">
                            REKOMENDASI #<?= $index + 1 ?>
                        </div>

                        <h2>
                            <?= h($item["Nama_Karier"]); ?>
                        </h2>

                        <span class="field">
                            <?= h(
                                $item["Bidang"] ??
                                "Bidang belum ditentukan"
                            ); ?>
                        </span>

                    </div>

                    <div class="score">

                        <strong>
                            <?= number_format(
                                (float) $item["Match_Score"],
                                2
                            ); ?>%
                        </strong>

                        <span>
                            Kecocokan skill
                        </span>

                    </div>

                </div>

                <p class="description">
                    <?= h(
                        $item["Deskripsi"] ??
                        "Belum ada deskripsi karier."
                    ); ?>
                </p>

                <div
                    class="progress"
                    role="progressbar"
                    aria-label="Persentase kecocokan skill"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    aria-valuenow="<?= (float) $item["Match_Score"]; ?>"
                >

                    <div
                        class="progress-fill"
                        style="width: <?= (float) $item["Match_Score"]; ?>%;"
                    ></div>

                </div>

            </article>

        <?php endforeach; ?>

    <?php endif; ?>

    <div class="actions">

        <a class="button" href="../../index.php">
            Kembali ke Dashboard
        </a>

        <a class="button secondary"
           href="hitung_skor_otomatis.php">
            Lihat Skor Skill
        </a>

    </div>

</main>

</body>
</html>
