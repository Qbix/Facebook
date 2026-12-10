<?php
/**
 * Migrate Facebook-sourced Streams/image attributes from the instagram*
 * names the Instagram plugin used to the platform* names this plugin writes.
 *
 * Only touches streams named Streams/image/facebook/*, so Instagram's own
 * photos are left alone. Idempotent: rows already migrated are skipped.
 *
 * Run once, after installing this plugin and before removing
 * Instagram/classes/Facebook.php.
 */
$map = array(
	'instagramUrl' => 'platformUrl',
	'instagramUser' => 'platformUser',
	'instagramCaption' => 'platformCaption',
	'instagramSource' => 'platformSource',
	'instagramThumbnailUrl' => 'platformThumbnailUrl'
);

$offset = 0;
$limit = 100;
$migrated = 0;
while (true) {
	$streams = Streams_Stream::select()
		->where(array('name like ' => 'Streams/image/facebook/%'))
		->limit($limit, $offset)
		->fetchDbRows();
	if (!$streams) {
		break;
	}
	foreach ($streams as $stream) {
		$attrs = $stream->getAllAttributes();
		$changed = false;
		foreach ($map as $from => $to) {
			if (array_key_exists($from, $attrs) and !array_key_exists($to, $attrs)) {
				$stream->setAttribute($to, $attrs[$from]);
				$stream->clearAttribute($from);
				$changed = true;
			}
		}
		if ($changed) {
			$stream->save();
			++$migrated;
		}
	}
	$offset += $limit;
}
echo "Facebook: migrated attributes on $migrated streams\n";
