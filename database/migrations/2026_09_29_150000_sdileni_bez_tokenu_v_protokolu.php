<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        // The subject ID already identifies the link. Its access token is secret.
        DB::table('audit_logs')
            ->select('id', 'payload')
            ->whereIn('action', ['share.create', 'share.update', 'share.extend', 'share.revoke'])
            ->whereNotNull('payload')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $payload = json_decode((string) $row->payload);
                    if (! is_object($payload) || ! property_exists($payload, 'token')) {
                        continue;
                    }

                    unset($payload->token);
                    DB::table('audit_logs')->where('id', $row->id)->update([
                        'payload' => (array) $payload === [] ? null : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ]);
                }
            });
    }

    // Do not restore credentials to the audit trail on rollback.
    public function down(): void {}
};
