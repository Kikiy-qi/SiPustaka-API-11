<?php

namespace App\Http\Requests;

use App\Models\Loan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLoanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tanggalKembaliRules = ['sometimes', 'required', 'date'];

        if ($this->filled('tanggal_pinjam')) {
            $tanggalKembaliRules[] = 'after_or_equal:tanggal_pinjam';
        } else {
            $loan = Loan::find($this->route('id'));

            if ($loan && $loan->tanggal_pinjam) {
                $tanggalKembaliRules[] = 'after_or_equal:'.$loan->tanggal_pinjam;
            }
        }

        return [
            'book_id' => ['sometimes', 'required', 'integer', 'exists:books,id'],
            'tanggal_pinjam' => ['sometimes', 'required', 'date'],
            'tanggal_kembali' => $tanggalKembaliRules,
            'status' => ['sometimes', 'required', Rule::in(['Dipinjam', 'Dikembalikan'])],
        ];
    }

    public function messages(): array
    {
        return [
            'book_id.required' => 'ID buku wajib diisi.',
            'book_id.integer' => 'ID buku harus berupa angka.',
            'book_id.exists' => 'Buku tidak ditemukan.',
            'tanggal_pinjam.required' => 'Tanggal pinjam wajib diisi.',
            'tanggal_pinjam.date' => 'Format tanggal pinjam tidak valid.',
            'tanggal_kembali.required' => 'Tanggal kembali wajib diisi.',
            'tanggal_kembali.date' => 'Format tanggal kembali tidak valid.',
            'tanggal_kembali.after_or_equal' => 'Tanggal kembali harus sama atau setelah tanggal pinjam.',
            'status.in' => 'Status harus bernilai Dipinjam atau Dikembalikan.',
        ];
    }
}