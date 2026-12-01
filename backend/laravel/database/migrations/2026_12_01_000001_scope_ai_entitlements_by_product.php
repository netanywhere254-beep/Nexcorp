<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_feature_entitlements', function (Blueprint $table) {
            $table->dropUnique('ai_feature_entitlements_organization_id_feature_key_unique');
            $table->unique(
                ['organization_id', 'product_key', 'feature_key'],
                'ai_feature_entitlements_org_product_feature_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('ai_feature_entitlements', function (Blueprint $table) {
            $table->dropUnique('ai_feature_entitlements_org_product_feature_unique');
            $table->unique(
                ['organization_id', 'feature_key'],
                'ai_feature_entitlements_organization_id_feature_key_unique'
            );
        });
    }
};
