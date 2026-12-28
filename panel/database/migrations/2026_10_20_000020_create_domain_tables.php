<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 域名与 Web 服务器工具：每个站点的子域和重定向、其自身的错误页面
     * 和 Web 服务器指令，以及子域和附加域名的套餐上限。
     */
    public function up(): void
    {
        Schema::create('subdomains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('name')->unique();
            // 相对于站点文件夹：subdomains/<label>，或主站文档根目录
            // 内的某个文件夹。
            $table->string('web_root', 200);
            $table->timestamps();
        });

        Schema::create('site_redirects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // domain：完整主机名（及其 www）；path：站点自身
            // 域名上的路径。
            $table->string('kind', 8);
            $table->string('source', 253);
            $table->boolean('with_www')->default(false);
            $table->string('target', 2000);
            $table->unsignedSmallInteger('code')->default(301);
            $table->boolean('keep_path')->default(true);
            $table->timestamps();
            $table->index(['kind', 'source']);
        });

        Schema::table('sites', function (Blueprint $table) {
            // "403"、"404"、"50x" => HTML。
            $table->jsonb('error_pages')->nullable();
            $table->text('nginx_directives')->nullable();
            $table->text('apache_directives')->nullable();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('max_subdomains')->nullable();
            $table->unsignedInteger('max_aliases')->nullable();
        });
        foreach (['Starter' => [5, 2], 'Professional' => [25, 10], 'Laravel Pro' => [50, 20]] as $name => [$subdomains, $aliases]) {
            DB::table('packages')->where('name', $name)->whereNull('max_subdomains')->update(['max_subdomains' => $subdomains, 'max_aliases' => $aliases]);
        }
    }

    public function down(): void
    {
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn(['max_subdomains', 'max_aliases']));
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn(['error_pages', 'nginx_directives', 'apache_directives']));
        Schema::dropIfExists('site_redirects');
        Schema::dropIfExists('subdomains');
    }
};
