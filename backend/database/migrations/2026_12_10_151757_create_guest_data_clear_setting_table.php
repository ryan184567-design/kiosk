<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('guest_data_clear_setting', function (Blueprint $table) {
            $table->id();
            $table->tinyInteger('time_type')->default(0)->comment('時間類型 0=日,1=月,2=年');
            $table->unsignedInteger('time_value')->default(180)->comment('保留時間');
            $table->tinyInteger('del_type')->default(0)->comment('刪除方法 0=軟刪除, 1=永久刪除');
            $table->tinyInteger('status')->default(1)->comment('使用狀態');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('guest_data_clear_setting');
    }
};
