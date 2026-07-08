### Monica CRM Envobyte Intern Assignment Readme

---

# Overview and Prerequisites

**Repository purpose**  
This repository contains a ready-to-copy implementation that adds **Favorite** and **Personal Note** support for contacts in Monica CRM, extends contact listing with search & favorite filters, provides a contacts statistics endpoint, and includes feature tests.

**Tech stack**  
- **Backend**: Laravel PHP  
- **Database**: MySQL (or compatible)  
- **Node**: **Node 16.x** (required)  
- **Package manager**: Yarn (recommended) or npm

**Prerequisites**  
- PHP 8.x, Composer  
- MySQL and DB user ready  
- Git  
- Node 16.x (use nvm-windows or official installer)  
- Yarn or npm  
- Optional: nvm-windows for Node version management

---

# Setup

**Clone and branch**
```bash
git clone https://github.com/<your-username>/<this-repo>.git
cd <this-repo>
git checkout -b envobyte-intern-assignment
```

**Environment**
```bash
cp .env.example .env
# Edit .env to set DB_DATABASE, DB_USERNAME, DB_PASSWORD, APP_URL
php artisan key:generate
```

**Install PHP dependencies**
```bash
composer install
```

**Install Node 16 and Yarn (Windows recommended)**
```cmd
:: Install nvm-windows (one-time via installer), then:
nvm install 16.20.2
nvm use 16.20.2

:: Enable corepack and yarn
corepack enable
corepack prepare yarn@stable --activate
yarn -v
```

**Install JS dependencies and build assets**
```bash
# If using Yarn
yarn install
yarn run build

# Or using npm
npm install
npm run build
```

**Database migrate and seed**
```bash
php artisan migrate
php artisan db:seed
```

**Clear caches and run server**
```bash
php artisan view:clear
php artisan cache:clear
php artisan config:clear
php artisan route:clear

php artisan serve --host=127.0.0.1 --port=8000
```

---

# Database and Model Changes

**Migration**  
Create a migration file `database/migrations/2026_07_08_000000_add_favorite_and_note_to_contacts.php` with the following content:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddFavoriteAndNoteToContacts extends Migration
{
    public function up()
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->boolean('is_favorite')->default(false)->after('some_existing_column');
            $table->text('personal_note')->nullable()->after('is_favorite');
        });
    }

    public function down()
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn(['is_favorite', 'personal_note']);
        });
    }
}
```

**Model update**  
Edit `app/Models/Contact.php` to include casts and fillable attributes:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    protected $fillable = [
        // existing fillable fields...
        'first_name',
        'last_name',
        'email',
        'is_favorite',
        'personal_note',
    ];

    protected $casts = [
        'is_favorite' => 'boolean',
    ];
}
```

---

# API Endpoints Routes Controllers Query and Stats

**Routes**  
Add the following to `routes/api.php` inside the authenticated API group (adjust middleware/group to match project conventions):

```php
Route::middleware('auth:api')->group(function () {
    // Contact listing already exists; we extend it to accept filters
    Route::get('contacts/favorites', [App\Http\Controllers\Api\ContactFavoriteController::class, 'index']);
    Route::post('contacts/{contact}/favorite', [App\Http\Controllers\Api\ContactFavoriteController::class, 'store']);
    Route::delete('contacts/{contact}/favorite', [App\Http\Controllers\Api\ContactFavoriteController::class, 'destroy']);
    Route::patch('contacts/{contact}/favorite', [App\Http\Controllers\Api\ContactFavoriteController::class, 'toggle']);

    Route::put('contacts/{contact}/note', [App\Http\Controllers\Api\ContactNoteController::class, 'update']);

    // Ensure contact show includes new fields (existing controller)
    Route::get('contacts/{contact}', [App\Http\Controllers\Api\ContactController::class, 'show']);

    // Stats
    Route::get('contacts/stats', [App\Http\Controllers\Api\ContactStatsController::class, 'index']);
});
```

**ContactFavoriteController** `app/Http/Controllers/Api/ContactFavoriteController.php`

```php
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class ContactFavoriteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $favorites = Contact::forUser($user)
            ->where('is_favorite', true)
            ->orderBy('last_name')
            ->paginate(20);

        return response()->json(['success' => true, 'data' => $favorites]);
    }

    public function store(Request $request, Contact $contact): JsonResponse
    {
        $this->authorizeContact($request->user(), $contact);
        $contact->update(['is_favorite' => true]);

        return response()->json(['success' => true, 'data' => $contact]);
    }

    public function destroy(Request $request, Contact $contact): JsonResponse
    {
        $this->authorizeContact($request->user(), $contact);
        $contact->update(['is_favorite' => false]);

        return response()->json(['success' => true, 'data' => $contact]);
    }

    public function toggle(Request $request, Contact $contact): JsonResponse
    {
        $this->authorizeContact($request->user(), $contact);
        $contact->update(['is_favorite' => !$contact->is_favorite]);

        return response()->json(['success' => true, 'data' => $contact]);
    }

    protected function authorizeContact($user, Contact $contact)
    {
        if ($contact->user_id !== $user->id) {
            abort(403);
        }
    }
}
```

**ContactNoteController** `app/Http/Controllers/Api/ContactNoteController.php`

```php
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class ContactNoteController extends Controller
{
    public function update(Request $request, Contact $contact): JsonResponse
    {
        $this->authorizeContact($request->user(), $contact);

        $data = $request->validate([
            'personal_note' => 'nullable|string',
        ]);

        $contact->update(['personal_note' => $data['personal_note'] ?? null]);

        return response()->json(['success' => true, 'data' => $contact]);
    }

    protected function authorizeContact($user, Contact $contact)
    {
        if ($contact->user_id !== $user->id) {
            abort(403);
        }
    }
}
```

**ContactController show**  
Ensure `show` returns the new fields. Example snippet inside `show`:

```php
public function show(Request $request, Contact $contact)
{
    $this->authorizeContact($request->user(), $contact);

    return response()->json([
        'success' => true,
        'data' => $contact->load(['relations_you_need']),
    ]);
}
```

**Centralized Query Scopes**  
Add a scope to `Contact` model to avoid duplicating query logic:

```php
public function scopeForUser($query, $user)
{
    return $query->where('user_id', $user->id);
}

public function scopeSearch($query, $term)
{
    if (!$term) return $query;
    $term = "%{$term}%";
    return $query->where(function ($q) use ($term) {
        $q->where('first_name', 'like', $term)
          ->orWhere('last_name', 'like', $term)
          ->orWhere('email', 'like', $term);
    });
}

public function scopeFilterFavorite($query, $favorite)
{
    if (is_null($favorite)) return $query;
    return $query->where('is_favorite', $favorite ? true : false);
}
```

**Extend contact listing** (example in `ContactController@index`):

```php
public function index(Request $request)
{
    $user = $request->user();
    $perPage = $request->get('per_page', 20);

    $contacts = Contact::forUser($user)
        ->search($request->get('search'))
        ->when($request->has('favorite'), function ($q) use ($request) {
            $q->filterFavorite((int)$request->get('favorite'));
        })
        ->orderBy('last_name')
        ->paginate($perPage);

    return response()->json(['success' => true, 'data' => $contacts]);
}
```

**ContactsStatsController** `app/Http/Controllers/Api/ContactStatsController.php`

```php
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use Illuminate\Http\Request;

class ContactStatsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $total = Contact::where('user_id', $user->id)->count();
        $favorites = Contact::where('user_id', $user->id)->where('is_favorite', true)->count();
        $withNotes = Contact::where('user_id', $user->id)->whereNotNull('personal_note')->count();

        return response()->json([
            'success' => true,
            'data' => [
                'total_contacts' => $total,
                'favorite_contacts' => $favorites,
                'contacts_with_notes' => $withNotes,
            ],
        ]);
    }
}
```

---

# Tests

**Test 1 Mark a contact as favorite** `tests/Feature/MarkContactAsFavoriteTest.php`

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;

class MarkContactAsFavoriteTest extends TestCase
{
    use RefreshDatabase;

    public function test_mark_contact_as_favorite()
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->create(['user_id' => $user->id, 'is_favorite' => false]);

        $this->actingAs($user, 'api')
            ->postJson("/api/contacts/{$contact->id}/favorite")
            ->assertStatus(200)
            ->assertJsonPath('data.is_favorite', true);

        $this->assertDatabaseHas('contacts', [
            'id' => $contact->id,
            'is_favorite' => true,
        ]);
    }
}
```

**Test 2 Update personal note** `tests/Feature/UpdateContactPersonalNoteTest.php`

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;

class UpdateContactPersonalNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_personal_note()
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->create(['user_id' => $user->id, 'personal_note' => null]);

        $payload = ['personal_note' => 'Met at conference. Follow up.'];

        $this->actingAs($user, 'api')
            ->putJson("/api/contacts/{$contact->id}/note", $payload)
            ->assertStatus(200)
            ->assertJsonPath('data.personal_note', $payload['personal_note']);

        $this->assertDatabaseHas('contacts', [
            'id' => $contact->id,
            'personal_note' => $payload['personal_note'],
        ]);
    }
}
```

**Test 3 Filter contacts using favorite=1** `tests/Feature/FilterContactsByFavoriteTest.php`

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;

class FilterContactsByFavoriteTest extends TestCase
{
    use RefreshDatabase;

    public function test_filter_contacts_by_favorite()
    {
        $user = User::factory()->create();
        Contact::factory()->count(3)->create(['user_id' => $user->id, 'is_favorite' => true]);
        Contact::factory()->count(2)->create(['user_id' => $user->id, 'is_favorite' => false]);

        $this->actingAs($user, 'api')
            ->getJson('/api/contacts?favorite=1')
            ->assertStatus(200)
            ->assertJsonPath('data.total', 3);
    }
}
```

**Run tests**
```bash
php artisan test
# or
vendor/bin/phpunit
```

---

# Troubleshooting and Commit Guidelines

**Common issues and fixes**
- **Engine mismatch**: If `yarn install` errors with `Expected version "16.x"`, switch Node to 16 via nvm and reinstall.
- **Missing manifest**: Run `yarn run build` (or `npm run build`) to generate `mix-manifest.json` or Vite `build/manifest.json`.
- **Webpack / Mix errors**: If `laravel-mix` expects webpack 4, pin `webpack@4.46.0` and `webpack-cli@3.3.12` or upgrade `laravel-mix` to a webpack-5 compatible version.
- **Yarn not recognized**: enable corepack or install yarn globally: `npm install -g yarn`.

**Commit guidelines**
- Make small, meaningful commits. Example messages:
  - `Add migration for is_favorite and personal_note`
  - `Add Contact scopes for search and favorite filtering`
  - `Add favorite and note API endpoints`
  - `Add contacts stats endpoint`
  - `Add feature tests for favorite and notes`

---

**Final notes**  
- Replace placeholder values (repository URL, migration timestamp, column `after` target) to match your project.  
- Keep `Node 16.x` active when installing JS dependencies.  
- If you want, copy the migration, controllers, model changes, routes, and tests exactly into your Monica clone and run the setup steps above.

**Estimated time spent**: _replace with your actual time spent_

--- 

**End of README.md**