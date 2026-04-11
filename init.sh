#!/bin/bash
# init.sh — Scaffold Laravel project structure for laravel-audit-trail
set -e

MODULE="laravel-audit-trail"
echo "Scaffolding $MODULE..."

# Create directory structure
mkdir -p src/Http/Controllers
mkdir -p src/Http/Requests
mkdir -p src/Models
mkdir -p src/Services
mkdir -p src/Repositories
mkdir -p src/Providers
mkdir -p database/migrations
mkdir -p database/seeders
mkdir -p routes
mkdir -p tests/Feature
mkdir -p tests/Unit
mkdir -p config

# composer.json
cat > composer.json << 'EOF'
{
    "name": "kasidit-wansudon/laravel-audit-trail",
    "description": "laravel-audit-trail Laravel module",
    "type": "library",
    "require": {
        "php": "^8.2",
        "laravel/framework": "^11.0"
    },
    "require-dev": {
        "phpunit/phpunit": "^11.0",
        "fakerphp/faker": "^1.23"
    },
    "autoload": {
        "psr-4": {
            "OakStack\\LaravelAuditTrail\\": "src/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "OakStack\\LaravelAuditTrail\\Tests\\": "tests/"
        }
    }
}
EOF

# routes/api.php
cat > routes/api.php << 'EOF'
<?php
// API routes for laravel-audit-trail
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->group(function () {
    // Define routes here
});
EOF

# .gitignore
cat > .gitignore << 'EOF'
/vendor/
.env
.phpunit.cache
/storage/*.key
*.log
EOF

echo "✅ $MODULE scaffold complete!"
echo "Next: composer install && php artisan migrate"
