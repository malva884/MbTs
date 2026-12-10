<?php

namespace App\Http\Controllers;

use App\Models\AiBusinessRule;
use Illuminate\Http\Request;

class AiBusinessRuleController extends Controller
{
    public function list(Request $request)
    {
        $sortByName = $request->get('sortBy') ?: 'ordine';
        $orderBy = $request->get('orderBy') ?: 'asc';
        $search = $request->get('search');
        $attiva = $request->get('attiva');

        $query = AiBusinessRule::query();

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('nome', 'Like', '%' . $search . '%')
                    ->orWhere('parole_chiave', 'Like', '%' . $search . '%')
                    ->orWhere('regola', 'Like', '%' . $search . '%');
            });
        }

        if ($attiva !== null && $attiva !== '') {
            $query->where('attiva', $attiva == 1);
        }

        $objs = $query->orderBy($sortByName, $orderBy)
            ->orderBy('id')
            ->paginate($request->itemsPerPage ?? 10, ['*'], 'page', $request->page ?? 1);

        return response()->json($objs);
    }

    public function store(Request $request)
    {
        $request->validate([
            'nome' => 'required|string|max:255',
            'regola' => 'required|string',
            'parole_chiave' => 'nullable|string|max:255',
            'ordine' => 'nullable|integer|min:0',
        ]);

        $obj = AiBusinessRule::create([
            'nome' => $request->nome,
            'parole_chiave' => $request->parole_chiave,
            'regola' => $request->regola,
            'attiva' => $request->attiva ? true : false,
            'ordine' => $request->ordine ?? 0,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Regola salvata',
            'color' => 'success',
            'obj' => $obj,
        ]);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'nome' => 'required|string|max:255',
            'regola' => 'required|string',
            'parole_chiave' => 'nullable|string|max:255',
            'ordine' => 'nullable|integer|min:0',
        ]);

        $obj = AiBusinessRule::find($id);
        if (!$obj) {
            return response()->json([
                'success' => false,
                'message' => 'Regola non trovata',
                'color' => 'error',
            ], 404);
        }

        $obj->nome = $request->nome;
        $obj->parole_chiave = $request->parole_chiave;
        $obj->regola = $request->regola;
        $obj->attiva = $request->attiva ? true : false;
        $obj->ordine = $request->ordine ?? 0;
        $obj->save();

        return response()->json([
            'success' => true,
            'message' => 'Regola aggiornata',
            'color' => 'success',
            'obj' => $obj,
        ]);
    }

    public function destroy($id)
    {
        $obj = AiBusinessRule::find($id);
        if ($obj) {
            $obj->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Regola eliminata',
            'color' => 'success',
            'obj' => null,
        ]);
    }
}
