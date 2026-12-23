<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use Illuminate\Http\Request;

class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $query = Expense::query()->latest('expense_date')->latest('id');
        if ($request->filled('from')) $query->whereDate('expense_date', '>=', $request->input('from'));
        if ($request->filled('to')) $query->whereDate('expense_date', '<=', $request->input('to'));
        return $query->limit(100)->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'category' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'expense_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        return response()->json(Expense::create($data), 201);
    }
}
