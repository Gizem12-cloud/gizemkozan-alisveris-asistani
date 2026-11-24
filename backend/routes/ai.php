<?php

use App\Mcp\Servers\MagazaServer;
use Laravel\Mcp\Facades\Mcp;

// Mimari revizyon 6 (2026-11-24): yerel (stdio) MCP sunucusu — salt okuma. Başlatma: php artisan mcp:start magaza
// (Claude Desktop yapılandırması: docs/MIMARI.md → 13.6). Web (HTTP) sunucusu YOK: internete açma + kimlik doğrulama SONRA.md.
Mcp::local('magaza', MagazaServer::class);
