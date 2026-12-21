<?php

// Included only in the authenticated synthetic MariaDB/HTTP lab.
$dir = $clone . '/config/whats-new';
$path = $dir . '/manifest.json';
$originalManifest = file_get_contents($path);
$manifest = json_decode($originalManifest, true, 12, JSON_THROW_ON_ERROR);
$first = json_decode(file_get_contents($dir . '/luna-000001.json'), true, 12, JSON_THROW_ON_ERROR);
$replaceManifest = static function (array $releases, string|null $current) use ($path, $manifest): void {
    file_put_contents($path, json_encode(array_replace($manifest, ['releases'=>$releases, 'current_release'=>$current]), JSON_THROW_ON_ERROR));
};
$fake = static function (int $order, string $date, array $entries) use ($first, $dir): string {
    $id = sprintf('test-luna-%06d', $order);
    file_put_contents("$dir/$id.json", json_encode(array_replace($first, [
        'release_id'=>$id,'release_order'=>$order,'display_version'=>"6.9.$order-test",'published_on'=>$date,'entries'=>$entries,
    ]), JSON_THROW_ON_ERROR));
    return $id;
};
$restricted = ['entry_id'=>'restricted','category'=>'important','title'=>'Marker redacted','summary'=>'Visible only with the exports permission and module.',
    'audience'=>['module'=>'sales','permission'=>'sales.write']];
$intermediate = $fake(2, '2027-01-01', [$first['entries'][0], $restricted]);
$latest = $fake(3, '2027-02-01', [$restricted]);
try {
    $replaceManifest(['luna-000001',$intermediate,$latest], $latest);
    $db->exec("UPDATE users SET created_at='2026-12-01' WHERE id IN ($owner,$viewer)");
    [, $body] = $request($notes.'/pending', $newDevice);
    $assert(array_column(json_decode($body, true)['releases'], 'release_id') === [$latest,$intermediate], 'L29 skipped intermediate release is independently pending, newest first');
    [, $body] = $request($notes.'/pending', $viewerCookie);
    $assert(array_column(json_decode($body, true)['releases'], 'release_id') === [$intermediate,'luna-000001'] && !str_contains($body,'Marker redacted'),
        'L29 never shows an empty release nor emits gated entries');
    [, $devicePage] = $request($notes, $newDevice);
    preg_match('/name="csrf-token" content="([^"]+)"/', $devicePage, $deviceToken);
    $request($notes.'/acknowledge', $newDevice, ['_token'=>$deviceToken[1],'release'=>$latest]);
    [, $body] = $request($notes.'/pending', $newDevice);
    $assert(array_column(json_decode($body, true)['releases'], 'release_id') === [$intermediate], 'L29 confirming latest does not confirm intermediate release');
    [, $body] = $request($notes . '?category=important&release=' . $intermediate, $newDevice);
    $assert(str_contains($body, 'Marker redacted') && !str_contains($body, 'Le novità hanno un posto fisso'), 'L29 archive filters by category and release without JavaScript');
    $db->exec("UPDATE users SET created_at='2027-02-02' WHERE id=$owner");
    [, $body] = $request($notes.'/pending', $newDevice);
    $assert(json_decode($body, true)['releases'] === [], 'L29 new users do not inherit releases published before their creation');
    $db->exec("UPDATE users SET created_at='2026-12-01' WHERE id=$owner");
    $replaceManifest(['luna-000001',$intermediate], $intermediate);
    [, $body] = $request($notes, $newDevice);
    $assert(!str_contains($body, '6.9.3-test'), 'L29 rollback cannot offer a version absent from the installed manifest');
    $replaceManifest(['luna-000001',$intermediate,$latest], $latest);
    [, $body] = $request($notes.'/pending', $newDevice);
    $assert(array_column(json_decode($body, true)['releases'], 'release_id') === [$intermediate], 'L29 redeploy respects the original acknowledgement');
    file_put_contents("$dir/$intermediate.json", '{');
    [, $body] = $request($notes, $newDevice);
    $assert(str_contains($body, '6.9.3-test') && !str_contains($body, '6.9.2-test'), 'L29 an invalid historical file does not disable valid entries');
    file_put_contents($path, '{');
    [$code, $body] = $request($notes, $newDevice);
    [$normal] = $request('/dashboard', $newDevice);
    $assert($code === 200 && str_contains($body, 'non è disponibile') && $normal === 200, 'L29 malformed manifest neither blocks archive nor operational pages');
} finally {
    file_put_contents($path, $originalManifest);
}
