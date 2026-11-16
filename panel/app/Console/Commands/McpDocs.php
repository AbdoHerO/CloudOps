<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mcp\ApiDocument;
use Illuminate\Console\Command;

/**
 * Write docs/MCP-API.md from the MCP tools (the reference must never drift from the server).
 */
final class McpDocs extends Command
{
    protected $signature = 'cloudops:mcp:docs {--path= : where to write it (default: the repository\'s docs/MCP-API.md)}';

    protected $description = 'Generate the MCP API reference (docs/MCP-API.md) from the MCP tools';

    public function handle(ApiDocument $document): int
    {
        $path = (string) ($this->option('path') ?: base_path('../docs/MCP-API.md'));
        if (! is_dir(dirname($path))) {
            $this->error('No folder '.dirname($path).': pass --path.');

            return self::FAILURE;
        }
        file_put_contents($path, $document->render());
        $this->info("Wrote {$path}.");

        return self::SUCCESS;
    }
}
