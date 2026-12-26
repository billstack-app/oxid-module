<?php

/**
 * CI only: the picture part of contract-test.php (product_pictures, picture_upload,
 * product_pictures_update). Uses its helpers and runs last, because it gives the seeded articles
 * pictures, straight in the table and in the shop's picture folder.
 *
 * Every test picture is one flat colour, so a check can tell which picture an address delivers.
 * The module loads its pictures from media-server.py, which serves BS_MEDIA_DIR and logs every
 * connection to BS_MEDIA_LOG.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

const BS_COLOURS = [
    'red' => [220, 30, 30], 'green' => [30, 160, 60], 'blue' => [30, 60, 200], 'white' => [240, 240, 240],
    'yellow' => [240, 220, 40], 'cyan' => [40, 200, 220], 'magenta' => [210, 40, 200], 'black' => [15, 15, 15],
];
const BS_MEDIA = 'https://media.billstack.app';
const BS_MAX_BYTES = 20971520;

function bs_check_pictures(array $bs, PDO $pdo, array $setup)
{
    foreach (array_keys(BS_COLOURS) as $colour) {
        bs_jpeg($bs['media_dir'] . "/$colour.jpg", $colour);
    }
    bs_check_picture_reads($bs, $pdo, $setup['articles']);
    $names = bs_check_picture_uploads($bs);
    bs_check_picture_updates($bs, $pdo, $setup['articles'], $names);
    bs_check_picture_variants($bs, $pdo, $setup['articles'], $names);
    bs_check_picture_limits($bs, $pdo, $setup['articles'], $names);
}

// ---------------------------------------------------------------- product_pictures

function bs_check_picture_reads(array $bs, PDO $pdo, array $articles)
{
    $cup = $articles['cup'];
    foreach (['1/BS_Alt_1.jpg' => 'cyan', '2/BS_Alt_2.jpg' => 'magenta', '5/BS_Alt_5.jpg' => 'yellow', 'thumb/BS_Alt_th.jpg' => 'black', 'icon/BS_Alt_ico.jpg' => 'black'] as $file => $colour) {
        bs_jpeg(bs_master($bs) . '/' . $file, $colour);
    }
    bs_set_pictures($pdo, $cup, [1 => 'BS_Alt_1.jpg', 2 => 'BS_Alt_2.jpg', 4 => 'nopic.jpg', 5 => 'BS_Alt_5.jpg'], 'BS_Alt_th.jpg', 'BS_Alt_ico.jpg');
    bs_set_pictures($pdo, $articles['art07'], [1 => 'BS_Alt_1.jpg']);
    bs_set_pictures($pdo, $articles['art00'], [1 => 'BS_Ohne_Datei.jpg']);
    bs_set_pictures($pdo, $articles['var_parent'], [1 => 'BS_Alt_1.jpg', 2 => 'BS_Alt_2.jpg']);
    $before = bs_listing_state($pdo, $cup);

    $response = bs_request($bs, 'GET', 'product_pictures', ['id' => $cup]);
    bs_fixture($bs, 'product_pictures/with-gaps.json', $response);
    $address = $bs['base_url'] . '/out/pictures/master/product';
    $max = strpos($bs['oxid_version'], '6.1') === 0 ? 7 : 12;
    bs_check(
        $response['status'] === 200 && $response['json'] === [
            'id' => $cup,
            'pictures' => [
                ['file' => 'BS_Alt_1.jpg', 'url' => $address . '/1/BS_Alt_1.jpg'],
                ['file' => 'BS_Alt_2.jpg', 'url' => $address . '/2/BS_Alt_2.jpg'],
                ['file' => 'BS_Alt_5.jpg', 'url' => $address . '/5/BS_Alt_5.jpg'],
            ],
            'max' => $max,
        ],
        "product_pictures lists the filled slots in order, without the gap and nopic.jpg, max $max (" . $response['body'] . ')'
    );
    bs_check(array_column(bs_pictures($bs, $cup), 'url') === bs_images($bs, $cup), 'product_pictures has the addresses product lists under images');
    bs_check(bs_listing_state($pdo, $cup) === $before, 'product_pictures wrote nothing');

    $response = bs_request($bs, 'GET', 'product_pictures', ['id' => $articles['var_s']]);
    bs_fixture($bs, 'product_pictures/variant-without-own.json', $response);
    bs_check($response['status'] === 200 && $response['json']['pictures'] === [], 'product_pictures of a variant without own pictures is empty');
    bs_check(count(bs_images($bs, $articles['var_s'])) === 2, 'while product shows it with the two pictures of its parent');
    $response = bs_request($bs, 'GET', 'product_pictures', ['id' => $articles['art00']]);
    bs_fixture($bs, 'product_pictures/file-missing.json', $response);
    bs_check($response['status'] === 200 && $response['json']['pictures'] === [['file' => 'BS_Ohne_Datei.jpg', 'url' => null]], 'a stored picture without a file has url null');

    $response = bs_request($bs, 'GET', 'product_pictures', ['id' => 'bsdoesnotexist']);
    bs_expect_error($response, 404, 'product_not_found', 'product_pictures of an unknown article');
    bs_fixture($bs, 'product_pictures/not-found.json', $response);
    bs_expect_error(bs_request($bs, 'GET', 'product_pictures'), 422, 'invalid_id', 'product_pictures without id');
    foreach ([['POST', 'product_pictures', []], ['GET', 'picture_upload', null], ['GET', 'product_pictures_update', null]] as $case) {
        bs_expect_error(bs_request($bs, $case[0], $case[1], [], $case[2]), 405, 'method_not_allowed', $case[0] . ' on ' . $case[1]);
    }
}

// ---------------------------------------------------------------- picture_upload

/**
 * @return string[] uploaded file names by colour
 */
function bs_check_picture_uploads(array $bs)
{
    $folder = bs_master($bs) . '/1';
    $names = [];
    foreach (['red', 'green', 'blue', 'white'] as $colour) {
        $names[$colour] = "bs-tasse-$colour-aB3dE5fG7hJ9.jpg";
        $size = filesize($bs['media_dir'] . "/$colour.jpg");
        // Port 443 may be named.
        $response = bs_upload($bs, ($colour === 'green' ? BS_MEDIA . ':443' : BS_MEDIA) . "/$colour.jpg", $names[$colour]);
        bs_fixture($bs, "picture_upload/$colour.json", $response);
        bs_check(
            $response['status'] === 200
            && $response['json'] === ['file' => $names[$colour], 'width' => 900, 'height' => 600, 'bytes' => $size, 'loaded' => true]
            && md5_file("$folder/{$names[$colour]}") === md5_file($bs['media_dir'] . "/$colour.jpg"),
            "picture_upload stores the $colour picture unchanged (" . $response['body'] . ')'
        );
    }
    $picture = bs_fetch($bs['base_url'] . '/out/pictures/master/product/1/' . $names['red']);
    bs_check($picture['status'] === 200 && bs_colour($picture['body']) === 'red', 'the web server delivers the stored picture');

    $response = bs_upload($bs, BS_MEDIA . '/red.jpg', $names['red']);
    bs_fixture($bs, 'picture_upload/repeat.json', $response);
    bs_check($response['status'] === 200 && $response['json']['loaded'] === false && $response['json']['width'] === 900 && $response['json']['bytes'] === filesize("$folder/{$names['red']}"), 'the same upload again answers loaded false');
    bs_check(bs_log_count($bs, 'GET /red.jpg') === 1, 'and does not load the picture again');

    file_put_contents("$folder/bs-kaputt.jpg", 'half a picture');
    $response = bs_upload($bs, BS_MEDIA . '/red.jpg', 'bs-kaputt.jpg');
    bs_check($response['status'] === 200 && $response['json']['loaded'] === true && bs_colour(file_get_contents("$folder/bs-kaputt.jpg")) === 'red', 'a broken file under the name is loaded again');
    $response = bs_upload($bs, BS_MEDIA . '/red.jpg', str_repeat('a', 124) . '.jpg');
    bs_check($response['status'] === 200, 'a name of 128 characters is accepted');

    // ---- refused addresses: none of them may open a connection
    $connections = bs_log_count($bs, 'CONNECT ');
    $refused = [
        'http://media.billstack.app/red.jpg', 'HTTPS://MEDIA.BILLSTACK.APP/red.jpg', 'https://example.com/red.jpg',
        'https://media.billstack.app.example.com/red.jpg', 'https://media.billstack.app@example.com/red.jpg',
        'https://user:secret@media.billstack.app/red.jpg', 'https://media.billstack.app:8443/red.jpg',
        'https://media.billstack.app:443@example.com/red.jpg', 'https://media.billstack.app', 'https://media.billstack.app\\@example.com/red.jpg',
        'https://media.billstack.app?/red.jpg', "https://media.billstack.app/red.jpg\n", 'https://media.billstack.app/r ed.jpg',
        '//media.billstack.app/red.jpg', 'file:///etc/hostname', 'https://127.0.0.1/red.jpg', '', null, 7, [BS_MEDIA . '/red.jpg'],
    ];
    foreach ($refused as $url) {
        bs_expect_error(bs_upload($bs, $url, 'bs-abgelehnt.jpg'), 422, 'picture_url_not_allowed', 'picture_upload from ' . json_encode($url, JSON_UNESCAPED_SLASHES));
    }
    bs_fixture($bs, 'picture_upload/url-not-allowed.json', bs_upload($bs, 'https://example.com/red.jpg', 'bs-abgelehnt.jpg'));
    $badNames = [
        '../bs-abgelehnt.jpg', '../../../../bs-abgelehnt.jpg', 'a/bs.jpg', 'a\\bs.jpg', 'bs abgelehnt.jpg', 'bs-abgelehnt.php', 'bs-abgelehnt.php.jpg',
        'bs-abgelehnt.jpeg', 'bs-abgelehnt.JPG', '-bs-abgelehnt.jpg', '.jpg', '.htaccess', "bs-abgelehnt.jpg\n", 'bs-größe.jpg', str_repeat('a', 125) . '.jpg', '', null, 7,
    ];
    foreach ($badNames as $name) {
        bs_expect_error(bs_upload($bs, BS_MEDIA . '/red.jpg', $name), 422, 'invalid_name', 'picture_upload as ' . substr((string) json_encode($name), 0, 60));
    }
    bs_fixture($bs, 'picture_upload/invalid-name.json', bs_upload($bs, BS_MEDIA . '/red.jpg', '../bs-abgelehnt.jpg'));
    bs_expect_error(bs_request($bs, 'POST', 'picture_upload', [], ['url' => BS_MEDIA . '/red.jpg', 'name' => 'bs-abgelehnt.jpg', 'slot' => 2]), 422, 'unknown_field', 'picture_upload with an unknown field');
    bs_check(bs_log_count($bs, 'CONNECT ') === $connections, 'refused addresses and names open no connection');

    // ---- answers of the media host that are no picture
    file_put_contents($bs['media_dir'] . '/page.jpg', '<html><body>Not a picture</body></html>');
    $image = imagecreatetruecolor(20, 20);
    imagepng($image, $bs['media_dir'] . '/png.jpg');
    $cases = [
        'redirect' => [502, 'picture_not_loaded', ['status' => 302, 'curl_errno' => 0]],
        'does-not-exist' => [502, 'picture_not_loaded', ['status' => 404, 'curl_errno' => 0]],
        'page' => [422, 'picture_not_supported', []],
        'png' => [422, 'picture_not_supported', []],
        'endless' => [422, 'picture_too_large', ['max_bytes' => BS_MAX_BYTES]],
    ];
    foreach ($cases as $file => $case) {
        $response = bs_upload($bs, BS_MEDIA . "/$file.jpg", 'bs-abgelehnt.jpg');
        bs_fixture($bs, "picture_upload/$file.json", $response);
        bs_expect_error($response, $case[0], $case[1], "picture_upload of $file.jpg");
        bs_check($response['json'] === array_merge(['error' => $case[1]], $case[2]), "picture_upload of $file.jpg names " . ($case[2] === [] ? 'no details' : implode(', ', array_keys($case[2]))));
    }
    bs_check(bs_log_count($bs, 'GET /redirect.jpg') === 1 && bs_log_count($bs, 'GET /redirect-target.jpg') === 0, 'a redirect is not followed');
    $sent = bs_log_value($bs, 'SENT /endless.jpg ');
    // The host offers 128 MB; what it got rid of includes the buffers between the two processes.
    bs_check($sent !== null && $sent < 3 * BS_MAX_BYTES, 'an endless picture is stopped during the transfer (the host got rid of ' . var_export($sent, true) . ' bytes)');
    $response = bs_upload($bs, BS_MEDIA . '/cut-off.jpg', 'bs-abgelehnt.jpg');
    bs_fixture($bs, 'picture_upload/cut-off.json', $response);
    bs_expect_error($response, 502, 'picture_not_loaded', 'picture_upload of a transfer that breaks off');
    bs_check($response['json']['status'] === 200 && $response['json']['curl_errno'] > 0, 'a transfer that breaks off has a cURL error number (' . $response['body'] . ')');

    copy($bs['media_dir'] . '/red.jpg', $bs['media_dir'] . '/limit.jpg');
    $handle = fopen($bs['media_dir'] . '/limit.jpg', 'r+b');
    ftruncate($handle, BS_MAX_BYTES);
    fclose($handle);
    $response = bs_upload($bs, BS_MEDIA . '/limit.jpg', 'bs-genau-20-mb.jpg');
    bs_check($response['status'] === 200 && $response['json']['bytes'] === BS_MAX_BYTES, 'a picture of exactly 20 MB is accepted');

    chmod($folder, 0555);
    $response = bs_upload($bs, BS_MEDIA . '/red.jpg', 'bs-abgelehnt.jpg');
    chmod($folder, 0755);
    bs_fixture($bs, 'picture_upload/not-writable.json', $response);
    bs_expect_error($response, 500, 'pictures_not_writable', 'picture_upload into a folder without write access');

    bs_check(!file_exists("$folder/bs-abgelehnt.jpg") && glob("$folder/.billstack-*") === [], 'refused uploads leave no file behind, temporary ones included');
    bs_check(!preg_match('/^CONNECT (?!media\.billstack\.app:443$)/m', (string) file_get_contents($bs['media_log'])), 'the module connected to no other host than media.billstack.app');

    return $names;
}

// ---------------------------------------------------------------- product_pictures_update

function bs_check_picture_updates(array $bs, PDO $pdo, array $articles, array $names)
{
    $cup = $articles['cup'];
    $old = ['BS_Alt_1.jpg', 'BS_Alt_2.jpg', 'BS_Alt_5.jpg'];
    $four = [$names['red'], $names['green'], $names['blue'], $names['white']];

    // ---- refused calls first: they have to leave the article and the folders alone
    $max = bs_request($bs, 'GET', 'product_pictures', ['id' => $cup])['json']['max'];
    $refused = [
        'pictures-changed' => [409, 'pictures_changed', $cup, ['BS_Alt_1.jpg', 'BS_Alt_5.jpg'], $four],
        'picture-missing' => [422, 'picture_missing', $cup, $old, [$names['red'], 'bs-nie-geladen.jpg', 'BS_Fremd.jpg', '../../../../config.inc.php']],
        'no-pictures' => [422, 'no_pictures', $cup, $old, []],
        'duplicate-pictures' => [422, 'duplicate_pictures', $cup, $old, [$names['red'], $names['blue'], $names['red']]],
        'too-many-pictures' => [422, 'too_many_pictures', $cup, $old, array_map(function ($number) {
            return "bs-viele-$number.jpg";
        }, range(0, $max))],
        'invalid-files' => [422, 'invalid_files', $cup, $old, ['main' => $names['red']]],
        'invalid-file' => [422, 'invalid_files', $cup, $old, [7]],
        'invalid-expected' => [422, 'invalid_expected', $cup, null, $four],
        'not-found' => [404, 'product_not_found', 'bsdoesnotexist', [], $four],
    ];
    $details = [
        'pictures-changed' => ['product' => bs_request($bs, 'GET', 'product_pictures', ['id' => $cup])['json']],
        'picture-missing' => ['files' => ['bs-nie-geladen.jpg', 'BS_Fremd.jpg', '../../../../config.inc.php']],
        'duplicate-pictures' => ['files' => [$names['red']]],
        'too-many-pictures' => ['max' => $max],
    ];
    $filesBefore = bs_picture_files($bs);
    $before = bs_listing_state($pdo, $cup);
    foreach ($refused as $label => $case) {
        list($status, $code, $id, $expected, $files) = $case;
        $response = bs_replace($bs, $label, $id, $expected, $files);
        bs_expect_error($response, $status, $code, "product_pictures_update, $label,");
        bs_check($response['json'] === array_merge(['error' => $code], isset($details[$label]) ? $details[$label] : []), "product_pictures_update, $label, has the documented details");
    }
    bs_expect_error(bs_request($bs, 'POST', 'product_pictures_update', [], ['id' => $cup, 'expected' => $old]), 422, 'no_pictures', 'product_pictures_update without files');
    bs_expect_error(bs_request($bs, 'POST', 'product_pictures_update', [], ['id' => $cup, 'expected' => $old, 'files' => $four, 'title' => 'x']), 422, 'unknown_field', 'product_pictures_update with an unknown field');
    chmod(bs_master($bs) . '/2', 0555);
    $response = bs_replace($bs, 'not-writable', $cup, $old, $four);
    chmod(bs_master($bs) . '/2', 0755);
    bs_expect_error($response, 500, 'pictures_not_writable', 'product_pictures_update into a folder without write access');
    bs_check(bs_listing_state($pdo, $cup) === $before, 'refused picture updates changed nothing on the article');
    bs_check(bs_picture_files($bs) === $filesBefore, 'refused picture updates changed no picture file');

    // ---- three against four, with a folder the shop does not have yet
    rename(bs_master($bs) . '/4', bs_master($bs) . '/4-bs');
    $rows = bs_article_rows($pdo, [$cup]);
    sleep(1);
    $response = bs_replace($bs, 'four', $cup, $old, $four);
    $after = bs_listing_state($pdo, $cup);
    foreach (glob(bs_master($bs) . '/4-bs/{,.}[!.]*', GLOB_BRACE) as $file) {
        rename($file, bs_master($bs) . '/4/' . basename($file));
    }
    rmdir(bs_master($bs) . '/4-bs');
    bs_check_replaced($bs, $pdo, $response, $cup, $four, ['red', 'green', 'blue', 'white'], 'four pictures against three');
    bs_check_written_columns($pdo, $rows, $cup, ['OXPIC1', 'OXPIC2', 'OXPIC3', 'OXPIC4', 'OXPIC5', 'OXTHUMB', 'OXICON'], 'four pictures against three', 'product_pictures_update');
    bs_check_only_changed(bs_without_timestamps($before), bs_without_timestamps($after), ['oxarticles'], 'four pictures against three (texts, categories and SEO data stay)', 'product_pictures_update');
    bs_check($rows[$cup]['OXTIMESTAMP'] !== $after['oxarticles'][0]['OXTIMESTAMP'], 'product_pictures_update moves the change time of the article');
    bs_check($rows[$cup]['OXSTOCK'] === $after['oxarticles'][0]['OXSTOCK'] && $rows[$cup]['OXPRICE'] === $after['oxarticles'][0]['OXPRICE'], 'product_pictures_update keeps stock and price');

    $page = bs_title_picture($bs, $cup);
    bs_check($page['status'] === 200 && $page['master'] === 'red' && $page['shown'] === 'red', 'the article page shows the new first picture, large and resized (' . json_encode($page) . ')');
    $other = bs_title_picture($bs, $articles['art07']);
    bs_check(
        array_column(bs_pictures($bs, $articles['art07']), 'file') === ['BS_Alt_1.jpg'] && $other['status'] === 200 && $other['master'] === 'cyan' && $other['shown'] === 'cyan',
        'another article with the same old picture still shows it (' . json_encode($other) . ')'
    );
    $GLOBALS['bs_findings'][] = "**Pictures.** `max` is $max (iPicCount not set). Article page after the update: `" . json_encode($page) . '`, another article with the same old file: `' . json_encode($other) . '`.';

    // ---- the same call again, as after a lost answer: `expected` still names the old pictures
    $before = bs_listing_state($pdo, $cup);
    sleep(1);
    $response = bs_replace($bs, 'repeat', $cup, $old, $four);
    bs_check($response['status'] === 200 && $response['json']['changed'] === false && array_column($response['json']['product']['pictures'], 'file') === $four, 'the same picture update again answers changed false');
    bs_check(bs_listing_state($pdo, $cup) === $before, 'and saves nothing (change time unchanged)');

    // ---- two against four, in another order; a picture in `expected` that is gone does no harm
    $rows = bs_article_rows($pdo, [$cup]);
    $response = bs_replace($bs, 'two-reordered', $cup, array_merge($four, ['BS_Alt_1.jpg']), [$names['blue'], $names['red']]);
    bs_check_replaced($bs, $pdo, $response, $cup, [$names['blue'], $names['red']], ['blue', 'red'], 'two pictures against four');
    bs_check_written_columns($pdo, $rows, $cup, ['OXPIC1', 'OXPIC2', 'OXPIC3', 'OXPIC4'], 'two pictures against four', 'product_pictures_update');
    $page = bs_title_picture($bs, $cup);
    bs_check($page['master'] === 'blue' && $page['shown'] === 'blue', 'the article page follows the new order (' . json_encode($page) . ')');

    // ---- the merchant's own files in another order
    bs_jpeg(bs_master($bs) . '/2/BS_Alt_2b.jpg', 'black');
    bs_set_pictures($pdo, $articles['art07'], [1 => 'BS_Alt_1.jpg', 2 => 'BS_Alt_2b.jpg']);
    $response = bs_replace($bs, 'own-reordered', $articles['art07'], ['BS_Alt_1.jpg', 'BS_Alt_2b.jpg'], ['BS_Alt_2b.jpg', 'BS_Alt_1.jpg']);
    bs_check_replaced($bs, $pdo, $response, $articles['art07'], ['BS_Alt_2b.jpg', 'BS_Alt_1.jpg'], ['black', 'cyan'], 'stored pictures in another order');

    // ---- one name, two pictures: the folder of the new position belongs to somebody else
    bs_jpeg(bs_master($bs) . '/1/BS_Gleich.jpg', 'yellow');
    bs_jpeg(bs_master($bs) . '/2/BS_Gleich.jpg', 'magenta');
    bs_set_pictures($pdo, $articles['art00'], [1 => 'BS_Gleich.jpg']);
    $before = bs_listing_state($pdo, $articles['art00']);
    $response = bs_replace($bs, 'picture-name-taken', $articles['art00'], ['BS_Gleich.jpg'], [$names['red'], 'BS_Gleich.jpg']);
    bs_expect_error($response, 422, 'picture_name_taken', 'product_pictures_update onto the file of another picture');
    bs_check($response['json']['files'] === ['BS_Gleich.jpg'] && bs_listing_state($pdo, $articles['art00']) === $before && bs_colour(file_get_contents(bs_master($bs) . '/2/BS_Gleich.jpg')) === 'magenta', 'and changes neither the article nor that file');

    $lost = array_diff_assoc($filesBefore, bs_picture_files($bs));
    bs_check($lost === [], 'no picture file was deleted or overwritten' . ($lost === [] ? '' : ' (' . implode(', ', array_keys($lost)) . ')'));
    bs_check(glob(bs_master($bs) . '/*/.billstack-*') === [], 'no temporary file is left');
}

// ---------------------------------------------------------------- variants

function bs_check_picture_variants(array $bs, PDO $pdo, array $articles, array $names)
{
    $parent = $articles['var_parent'];
    $variantS = $articles['var_s'];
    $variantM = $articles['var_m'];
    $old = ['BS_Alt_1.jpg', 'BS_Alt_2.jpg'];
    bs_jpeg(bs_master($bs) . '/1/BS_Eigenes.jpg', 'white');
    bs_set_pictures($pdo, $variantM, [1 => 'BS_Eigenes.jpg']);

    $rows = bs_article_rows($pdo, [$parent, $variantS, $variantM]);
    $long = bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$parent]);
    $response = bs_replace($bs, 'parent', $parent, $old, [$names['red'], $names['green']]);
    bs_check_replaced($bs, $pdo, $response, $parent, [$names['red'], $names['green']], ['red', 'green'], 'a variant parent');
    bs_check(bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$parent]) === $long, 'the parent keeps its long description');
    bs_check_written_columns($pdo, $rows, $parent, ['OXPIC1', 'OXPIC2'], 'variant parent', 'product_pictures_update');
    bs_check_written_columns($pdo, $rows, $variantS, [], 'variant S during the parent update', 'product_pictures_update');
    bs_check_written_columns($pdo, $rows, $variantM, [], 'variant M during the parent update', 'product_pictures_update');
    bs_check(bs_shown($bs, $variantM) === ['white'] && array_column(bs_pictures($bs, $variantM), 'file') === ['BS_Eigenes.jpg'], 'a variant with its own picture keeps it');
    bs_check(bs_shown($bs, $variantS) === ['red', 'green'] && bs_pictures($bs, $variantS) === [], 'a variant without its own picture shows the new ones of the parent');

    $rows = bs_article_rows($pdo, [$parent, $variantS, $variantM]);
    $before = bs_listing_state($pdo, $variantS);
    $response = bs_replace($bs, 'variant', $variantS, [], [$names['blue']]);
    bs_check_replaced($bs, $pdo, $response, $variantS, [$names['blue']], ['blue'], 'a variant');
    bs_check_written_columns($pdo, $rows, $variantS, ['OXPIC1'], 'variant S (title, price and stock not taken from the parent)', 'product_pictures_update');
    bs_check_only_changed(bs_without_timestamps($before), bs_without_timestamps(bs_listing_state($pdo, $variantS)), ['oxarticles'], 'variant S (long text not taken from the parent)', 'product_pictures_update');
    bs_check_written_columns($pdo, $rows, $parent, [], 'variant parent during the variant update', 'product_pictures_update');
    bs_check(bs_shown($bs, $variantS) === ['blue'], 'a variant with one own picture shows that one alone');

    bs_replace($bs, 'variant-same-first', $variantS, [$names['blue']], [$names['red']]);
    bs_check(
        array_column(bs_pictures($bs, $variantS), 'file') === [$names['red']] && bs_shown($bs, $variantS) === ['red', 'green'],
        'a variant with the first picture of its parent is filled up from the parent by OXID (documented)'
    );
}

// ---------------------------------------------------------------- iPicCount, other shops

function bs_check_picture_limits(array $bs, PDO $pdo, array $articles, array $names)
{
    $cup = $articles['cup'];
    $current = array_column(bs_pictures($bs, $cup), 'file');
    $config = $bs['shop_dir'] . '/source/cust_config.inc.php';
    bs_check(!file_exists($config), 'the shop has no cust_config.inc.php');
    // Config::_loadCustomConfig() reads it on every request, after config.inc.php.
    file_put_contents($config, '<?php $this->iPicCount = 1;');
    $response = bs_request($bs, 'GET', 'product_pictures', ['id' => $cup]);
    bs_fixture($bs, 'product_pictures/lower-max.json', $response);
    bs_check($response['json']['max'] === 1 && array_column($response['json']['pictures'], 'file') === $current && count($current) === 2, 'iPicCount 1 gives max 1, the stored pictures are still listed');
    $response = bs_replace($bs, 'too-many-for-the-shop', $cup, $current, [$names['red'], $names['green']]);
    bs_expect_error($response, 422, 'too_many_pictures', 'product_pictures_update with more pictures than the shop shows');
    bs_check($response['json']['max'] === 1, 'too_many_pictures names the max of the shop');
    unlink($config);

    // What the Enterprise Edition calls derived: the article belongs to another shop.
    $plain = $articles['plain'];
    $pdo->prepare('UPDATE oxarticles SET OXSHOPID = 2 WHERE OXID = ?')->execute([$plain]);
    $before = bs_listing_state($pdo, $plain);
    $response = bs_replace($bs, 'product-derived', $plain, [], [$names['red']]);
    bs_expect_error($response, 409, 'product_derived', 'product_pictures_update of an article of another shop');
    bs_expect_error(bs_request($bs, 'GET', 'product_pictures', ['id' => $plain]), 404, 'product_not_found', 'product_pictures of an article of another shop');
    bs_check(bs_listing_state($pdo, $plain) === $before, 'an article of another shop stays as it is');
    $pdo->prepare('UPDATE oxarticles SET OXSHOPID = 1 WHERE OXID = ?')->execute([$plain]);
}

// ================================================================ helpers

function bs_master(array $bs)
{
    return $bs['shop_dir'] . '/source/out/pictures/master/product';
}

function bs_jpeg($path, $colour)
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    $image = imagecreatetruecolor(900, 600);
    list($red, $green, $blue) = BS_COLOURS[$colour];
    imagefill($image, 0, 0, imagecolorallocate($image, $red, $green, $blue));
    imagejpeg($image, $path, 90);
}

/**
 * The colour of a test picture by its centre, or null when the bytes are no picture.
 */
function bs_colour($bytes)
{
    $image = @imagecreatefromstring((string) $bytes);
    if ($image === false) {
        return null;
    }
    $pixel = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) / 2), (int) (imagesy($image) / 2)));
    foreach (BS_COLOURS as $colour => $rgb) {
        if (abs($pixel['red'] - $rgb[0]) + abs($pixel['green'] - $rgb[1]) + abs($pixel['blue'] - $rgb[2]) < 45) {
            return $colour;
        }
    }

    return 'unknown';
}

/**
 * GET like a browser: follows the shop's redirects.
 */
function bs_fetch($url)
{
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 120, 'max_redirects' => 5, 'header' => 'Connection: close']]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach (isset($http_response_header) ? $http_response_header : [] as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
            $status = (int) $match[1];
        }
    }

    return ['status' => $status, 'body' => (string) $body];
}

/**
 * Status of the article page and the colours of its title picture: the link to the master picture
 * and the resized one the page shows (generated by the shop on the first request).
 */
function bs_title_picture(array $bs, $articleId)
{
    $page = bs_fetch($bs['base_url'] . '/index.php?cl=details&anid=' . $articleId);
    $colours = [];
    foreach (['#<a href="([^"]+)" id="zoom1"#', '#<img src="([^"]+)"[^>]*itemprop="image"#'] as $pattern) {
        $picture = preg_match($pattern, $page['body'], $match) ? bs_fetch(html_entity_decode($match[1])) : ['status' => 0, 'body' => ''];
        $colours[] = $picture['status'] === 200 ? bs_colour($picture['body']) : 'HTTP ' . $picture['status'];
    }

    return ['status' => $page['status'], 'master' => $colours[0], 'shown' => $colours[1]];
}

/**
 * Writes the picture columns past the models.
 *
 * @param string[] $files by slot
 */
function bs_set_pictures(PDO $pdo, $articleId, array $files, $thumb = '', $icon = '')
{
    $values = [];
    for ($slot = 1; $slot <= 12; $slot++) {
        $values["OXPIC$slot"] = isset($files[$slot]) ? $files[$slot] : '';
    }
    $values += ['OXTHUMB' => $thumb, 'OXICON' => $icon];
    $pdo->prepare('UPDATE oxarticles SET ' . implode(' = ?, ', array_keys($values)) . ' = ? WHERE OXID = ?')
        ->execute(array_merge(array_values($values), [$articleId]));
}

/**
 * The own pictures as product_pictures lists them.
 */
function bs_pictures(array $bs, $articleId)
{
    $response = bs_request($bs, 'GET', 'product_pictures', ['id' => $articleId]);

    return is_array($response['json']) && isset($response['json']['pictures']) ? $response['json']['pictures'] : null;
}

/**
 * The addresses product lists under images, inherited ones included.
 */
function bs_images(array $bs, $articleId)
{
    $response = bs_request($bs, 'GET', 'product', ['id' => $articleId]);

    return is_array($response['json']) && isset($response['json']['product']) ? $response['json']['product']['images'] : [];
}

/**
 * The colours behind bs_images(), each loaded over HTTP.
 */
function bs_shown(array $bs, $articleId)
{
    return array_map(function ($url) {
        $picture = bs_fetch($url);

        return $picture['status'] === 200 ? bs_colour($picture['body']) : 'HTTP ' . $picture['status'];
    }, bs_images($bs, $articleId));
}

function bs_upload(array $bs, $url, $name)
{
    return bs_request($bs, 'POST', 'picture_upload', [], ['url' => $url, 'name' => $name]);
}

function bs_replace(array $bs, $fixture, $articleId, $expected, $files)
{
    $response = bs_request($bs, 'POST', 'product_pictures_update', [], ['id' => $articleId, 'expected' => $expected, 'files' => $files]);
    bs_fixture($bs, "product_pictures_update/$fixture.json", $response);

    return $response;
}

/**
 * A successful update: the answer, the columns, and what the addresses deliver.
 */
function bs_check_replaced(array $bs, PDO $pdo, array $response, $articleId, array $files, array $colours, $label)
{
    $ok = $response['status'] === 200 && is_array($response['json']) && array_keys($response['json']) === ['product', 'changed'];
    bs_check($ok && $response['json']['changed'] === true, "product_pictures_update, $label: answers 200 with changed true" . ($ok ? '' : " (got {$response['status']} " . substr($response['body'], 0, 200) . ')'));
    if (!$ok) {
        return;
    }
    $read = bs_request($bs, 'GET', 'product_pictures', ['id' => $articleId]);
    bs_check($response['json']['product'] === $read['json'] && array_column($read['json']['pictures'], 'file') === $files, "product_pictures_update, $label: the answer is what product_pictures reads, in the order of the request");
    $row = bs_article_rows($pdo, [$articleId])[$articleId];
    $stored = [];
    for ($slot = 1; $slot <= 12; $slot++) {
        $stored[] = $row["OXPIC$slot"];
    }
    bs_check($stored === array_pad($files, 12, '') && $row['OXTHUMB'] === '' && $row['OXICON'] === '', "product_pictures_update, $label: the other picture columns, OXTHUMB and OXICON are empty");
    bs_check(bs_shown($bs, $articleId) === $colours, "product_pictures_update, $label: every address delivers the right picture");
}

/**
 * Checksums of all master pictures of articles by "<folder>/<file>".
 */
function bs_picture_files(array $bs)
{
    $files = [];
    foreach (glob(bs_master($bs) . '/*/*') as $path) {
        $files[basename(dirname($path)) . '/' . basename($path)] = md5_file($path);
    }

    return $files;
}

function bs_log_count(array $bs, $prefix)
{
    $count = 0;
    foreach (is_file($bs['media_log']) ? file($bs['media_log'], FILE_IGNORE_NEW_LINES) : [] as $line) {
        $count += strpos($line, $prefix) === 0 ? 1 : 0;
    }

    return $count;
}

/**
 * The number behind the last line with this prefix. Waits: the host writes it after the module left.
 */
function bs_log_value(array $bs, $prefix)
{
    for ($attempt = 0; $attempt < 50; $attempt++) {
        foreach (array_reverse(file($bs['media_log'], FILE_IGNORE_NEW_LINES)) as $line) {
            if (strpos($line, $prefix) === 0) {
                return (int) substr($line, strlen($prefix));
            }
        }
        usleep(100000);
    }

    return null;
}
