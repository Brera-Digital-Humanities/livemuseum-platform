<?php namespace Quivi\Poi\Updates;

use Db;
use Winter\Storm\Database\Updates\Migration;

/**
 * The API used to show everybody two demo collections that were not in the database. Bookmarks
 * could be saved in them: they move to a real collection of their user, with the same name.
 */
class BookmarkDemoFolders extends Migration
{
    const DEMO_FOLDERS = [
        701 => 'Weekend a Milano',
        702 => 'Arte moderna',
    ];

    public function up()
    {
        foreach (self::DEMO_FOLDERS as $demoId => $name) {
            if (Db::table('quivi_poi_bookmark_folders')->where('id', $demoId)->exists()) {
                continue; // a real collection got this id
            }

            $userIds = Db::table('quivi_poi_bookmarks')
                ->where('folder_id', $demoId)
                ->whereNull('deleted_at')
                ->distinct()
                ->pluck('user_id');

            foreach ($userIds as $userId) {
                $now = date('Y-m-d H:i:s');
                $folderId = Db::table('quivi_poi_bookmark_folders')->insertGetId([
                    'user_id' => $userId,
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                Db::table('quivi_poi_bookmarks')
                    ->where('folder_id', $demoId)
                    ->where('user_id', $userId)
                    ->update(['folder_id' => $folderId]);
            }

            // Removed bookmarks: no collection to keep
            Db::table('quivi_poi_bookmarks')->where('folder_id', $demoId)->update(['folder_id' => null]);
        }
    }

    public function down()
    {
        // The collections created here belong to the users now
    }
}
