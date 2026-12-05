<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiPustakaApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_login_get_me_and_logout(): void
    {
        $registerResponse = $this->postJson('/api/auth/register', [
            'name' => 'Rifki Aunur',
            'email' => 'rifki@example.com',
            'password' => 'praktikum123',
        ]);

        $registerResponse->assertCreated()
            ->assertJsonPath('message', 'Registrasi berhasil')
            ->assertJsonPath('user.email', 'rifki@example.com');

        $duplicateResponse = $this->postJson('/api/auth/register', [
            'name' => 'Rifki Duplikat',
            'email' => 'rifki@example.com',
            'password' => 'praktikum123',
        ]);

        $duplicateResponse->assertStatus(409)
            ->assertJsonPath('message', 'Email sudah terdaftar');

        $wrongPasswordResponse = $this->postJson('/api/auth/login', [
            'email' => 'rifki@example.com',
            'password' => 'salah123',
        ]);

        $wrongPasswordResponse->assertStatus(401)
            ->assertJsonPath('message', 'Email atau password salah');

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => 'rifki@example.com',
            'password' => 'praktikum123',
        ]);

        $loginResponse->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonStructure(['access_token', 'user' => ['id', 'name', 'email']]);

        $token = $loginResponse->json('access_token');

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('email', 'rifki@example.com');

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logout berhasil');

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertStatus(401);
    }

    public function test_public_can_view_books_and_only_authenticated_user_can_mutate_books(): void
    {
        $book = Book::create([
            'judul' => 'Pemrograman Laravel',
            'penulis' => 'Rifki',
            'penerbit' => 'Media Creative',
            'tahun_terbit' => 2025,
            'stok' => 10,
        ]);

        $this->getJson('/api/books')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.judul', 'Pemrograman Laravel');

        $this->getJson("/api/books/{$book->id}")
            ->assertOk()
            ->assertJsonPath('judul', 'Pemrograman Laravel');

        $this->getJson('/api/books/9999')
            ->assertStatus(404)
            ->assertJsonPath('message', 'Buku tidak ditemukan');

        $this->postJson('/api/books', [
            'judul' => 'Tanpa Token',
            'penulis' => 'Anonim',
            'penerbit' => 'Test',
            'tahun_terbit' => 2025,
            'stok' => 5,
        ])->assertStatus(401);

        $user = User::factory()->create();
        $token = $user->createToken('api-token')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/books', [
                'judul' => '',
                'penulis' => 'Rifki',
                'penerbit' => 'Media',
                'tahun_terbit' => 2025,
                'stok' => 'bukan-angka',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['judul', 'stok']);

        $created = $this->withToken($token)
            ->postJson('/api/books', [
                'judul' => 'Rest API Lanjut',
                'penulis' => 'Agus',
                'penerbit' => 'Telkom Press',
                'tahun_terbit' => 2026,
                'stok' => 15,
            ]);

        $created->assertCreated()
            ->assertJsonPath('judul', 'Rest API Lanjut')
            ->assertJsonPath('cover_url', null);

        $newId = $created->json('id');

        $this->withToken($token)
            ->patchJson("/api/books/{$newId}", [
                'judul' => 'Rest API Edisi Revisi',
                'stok' => 20,
            ])
            ->assertOk()
            ->assertJsonPath('judul', 'Rest API Edisi Revisi')
            ->assertJsonPath('stok', 20);

        $this->withToken($token)
            ->deleteJson("/api/books/{$newId}")
            ->assertOk()
            ->assertJsonPath('message', 'Buku berhasil dihapus');

        $this->assertDatabaseMissing('books', ['id' => $newId]);
    }

    private function fakeJpg(string $name, int $extraBytes = 0): UploadedFile
    {
        $minimalJpg = base64_decode(
            '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='
        );

        return UploadedFile::fake()->createWithContent(
            $name,
            $minimalJpg.($extraBytes > 0 ? str_repeat("\0", $extraBytes) : '')
        );
    }

    private function fakePng(string $name): UploadedFile
    {
        $minimalPng = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );

        return UploadedFile::fake()->createWithContent($name, $minimalPng);
    }

    public function test_book_cover_upload_validation_replacement_and_deletion(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $token = $user->createToken('api-token')->plainTextToken;

        $invalidMime = UploadedFile::fake()->createWithContent('dokumen.pdf', '%PDF-1.4 test');
        $this->withToken($token)
            ->post('/api/books', [
                'judul' => 'Buku Format Salah',
                'penulis' => 'Penulis',
                'penerbit' => 'Penerbit',
                'tahun_terbit' => 2025,
                'stok' => 5,
                'cover' => $invalidMime,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cover']);

        $oversizeCover = $this->fakeJpg('besar.jpg', 2200 * 1024);
        $this->withToken($token)
            ->post('/api/books', [
                'judul' => 'Buku Terlalu Besar',
                'penulis' => 'Penulis',
                'penerbit' => 'Penerbit',
                'tahun_terbit' => 2025,
                'stok' => 5,
                'cover' => $oversizeCover,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cover']);

        $firstCover = $this->fakeJpg('cover1.jpg');
        $createResponse = $this->withToken($token)
            ->post('/api/books', [
                'judul' => 'Buku Dengan Cover',
                'penulis' => 'Rifki',
                'penerbit' => 'Pustaka',
                'tahun_terbit' => 2025,
                'stok' => 7,
                'cover' => $firstCover,
            ], ['Accept' => 'application/json']);

        $createResponse->assertCreated()
            ->assertJsonMissingPath('cover')
            ->assertJsonPath('cover_name', 'cover1.jpg');

        $bookId = $createResponse->json('id');
        $book = Book::findOrFail($bookId);
        $firstCoverPath = $book->cover;

        $this->assertNotNull($firstCoverPath);
        Storage::disk('local')->assertExists($firstCoverPath);
        $createResponse->assertJsonPath('cover_url', url("/api/books/{$bookId}/cover"));

        $this->get("/api/books/{$bookId}/cover")
            ->assertOk();

        $secondCover = $this->fakePng('cover2.png');
        $updateResponse = $this->withToken($token)
            ->post("/api/books/{$bookId}", [
                '_method' => 'PATCH',
                'judul' => 'Buku Cover Baru',
                'cover' => $secondCover,
            ], ['Accept' => 'application/json']);

        $updateResponse->assertOk()
            ->assertJsonPath('judul', 'Buku Cover Baru')
            ->assertJsonPath('cover_name', 'cover2.png');

        $book->refresh();
        $secondCoverPath = $book->cover;

        Storage::disk('local')->assertMissing($firstCoverPath);
        Storage::disk('local')->assertExists($secondCoverPath);

        $this->withToken($token)
            ->deleteJson("/api/books/{$bookId}")
            ->assertOk();

        Storage::disk('local')->assertMissing($secondCoverPath);
    }

    public function test_book_cover_can_be_removed_with_remove_cover_flag(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $token = $user->createToken('api-token')->plainTextToken;

        $cover = $this->fakeJpg('sampul.jpeg');
        $createResponse = $this->withToken($token)
            ->post('/api/books', [
                'judul' => 'Buku Hapus Cover',
                'penulis' => 'Rifki',
                'penerbit' => 'Pustaka',
                'tahun_terbit' => 2025,
                'stok' => 4,
                'cover' => $cover,
            ], ['Accept' => 'application/json']);

        $bookId = $createResponse->json('id');
        $coverPath = Book::findOrFail($bookId)->cover;
        Storage::disk('local')->assertExists($coverPath);

        $this->withToken($token)
            ->patchJson("/api/books/{$bookId}", [
                'remove_cover' => true,
            ])
            ->assertOk()
            ->assertJsonPath('cover_url', null)
            ->assertJsonPath('cover_name', null);

        Storage::disk('local')->assertMissing($coverPath);

        $this->getJson("/api/books/{$bookId}/cover")
            ->assertStatus(404);
    }

    public function test_loans_require_auth_validate_input_and_enforce_ownership(): void
    {
        $budi = User::factory()->create(['email' => 'budi@example.com']);
        $andi = User::factory()->create(['email' => 'andi@example.com']);

        $tokenBudi = $budi->createToken('api-token')->plainTextToken;
        $tokenAndi = $andi->createToken('api-token')->plainTextToken;

        $book = Book::create([
            'judul' => 'Clean Architecture',
            'penulis' => 'Robert Martin',
            'penerbit' => 'Prentice Hall',
            'tahun_terbit' => 2017,
            'stok' => 3,
        ]);

        $this->getJson('/api/loans')->assertStatus(401);
        $this->postJson('/api/loans', [])->assertStatus(401);

        $this->withToken($tokenBudi)
            ->postJson('/api/loans', [
                'book_id' => 9999,
                'tanggal_pinjam' => '2026-11-27',
                'tanggal_kembali' => '2026-11-20',
                'status' => 'Hilang',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['book_id', 'tanggal_kembali', 'status']);

        $createLoan = $this->withToken($tokenBudi)
            ->postJson('/api/loans', [
                'book_id' => $book->id,
                'tanggal_pinjam' => '2026-11-27',
                'tanggal_kembali' => '2026-12-04',
            ]);

        $createLoan->assertCreated()
            ->assertJsonPath('user_id', $budi->id)
            ->assertJsonPath('book_id', $book->id)
            ->assertJsonPath('status', 'Dipinjam');

        $loanId = $createLoan->json('id');

        $this->app['auth']->forgetGuards();

        $this->withToken($tokenAndi)
            ->getJson('/api/loans')
            ->assertOk()
            ->assertJsonCount(1);

        $this->withToken($tokenAndi)
            ->patchJson("/api/loans/{$loanId}", [
                'status' => 'Dikembalikan',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Anda tidak memiliki izin untuk mengubah peminjaman ini');

        $this->withToken($tokenAndi)
            ->deleteJson("/api/loans/{$loanId}")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $this->withToken($tokenBudi)
            ->patchJson("/api/loans/{$loanId}", [
                'status' => 'Dikembalikan',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'Dikembalikan');

        $this->withToken($tokenBudi)
            ->deleteJson("/api/loans/{$loanId}")
            ->assertOk()
            ->assertJsonPath('message', 'Peminjaman berhasil dihapus');

        $this->assertDatabaseMissing('loans', ['id' => $loanId]);
    }

    public function test_cors_headers_are_returned_for_frontend_origin(): void
    {
        $response = $this->call('OPTIONS', '/api/books', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
    }
}
