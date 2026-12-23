<?php

namespace App\Repository;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class UserRepository
{
    private $model;

    private $key;

    public function __construct()
    {
        $this->model = new User;

        $this->key = 'id';
    }

    /**
     * Get all users
     *
     * @return Collection
     */
    public function list(
        string $select = '*',
        string $where = '',
        array $relation = [],
        array $whereRole = [],
        array $whereHasNested = []
    ) {
        $query = $this->model->query();

        $query->selectRaw($select);

        if (! empty($where)) {
            $query->whereRaw($where);
        }

        if (! empty($whereHasNested)) {
            applyNestedWhereHas($query, $whereHasNested);
        }

        if (! empty($whereRole)) {
            $query->role($whereRole);
        }

        if (count($relation) > 0) {
            $query->with($relation);
        }

        return $query->get();
    }

    /**
     * Paginated data for datatable
     *
     * @return Collection
     */
    public function pagination(
        string $select,
        string $where,
        array $relation,
        int $itemsPerPage,
        int $page,
        array $whereHas = [],
        string $orderBy = ''
    ) {
        $query = $this->model->query();

        $query->selectRaw($select);

        if (! empty($where)) {
            $query->whereRaw($where);
        }

        if (count($whereHas) > 0) {
            foreach ($whereHas as $queryItem) {
                if (! isset($queryItem['type'])) {
                    $query->whereHas($queryItem['relation'], function ($qd) use ($queryItem) {
                        $qd->whereRaw($queryItem['query']);
                    });
                } else {
                    $query->orWhereHas($queryItem['relation'], function ($qd) use ($queryItem) {
                        $qd->whereRaw($queryItem['query']);
                    });
                }
            }
        }

        if ($relation) {
            $query->with($relation);
        }

        if (! empty($orderBy)) {
            $query->orderByRaw($orderBy);
        }

        return $query->skip($page)->take($itemsPerPage)->get();
    }

    /**
     * Count users matching the given raw where clause and relation constraints.
     *
     * Mirrors the filters applied in pagination() so a paginated listing and its
     * total count stay in sync, without loading every matching row into memory.
     *
     * @param  array<int, array{relation: string, query: string, type?: string}>  $whereHas
     */
    public function countList(string $where = '', array $whereHas = []): int
    {
        $query = $this->model->query();

        if (! empty($where)) {
            $query->whereRaw($where);
        }

        if (count($whereHas) > 0) {
            foreach ($whereHas as $queryItem) {
                if (! isset($queryItem['type'])) {
                    $query->whereHas($queryItem['relation'], function ($qd) use ($queryItem) {
                        $qd->whereRaw($queryItem['query']);
                    });
                } else {
                    $query->orWhereHas($queryItem['relation'], function ($qd) use ($queryItem) {
                        $qd->whereRaw($queryItem['query']);
                    });
                }
            }
        }

        return $query->count();
    }

    /**
     * Store new user
     */
    public function store(array $data)
    {
        $query = $this->model->query();

        return $query->create($data);
    }

    public function update(
        array $data,
        string $key,
        string $value
    ) {
        return $this->model->where($key, $value)
            ->update($data);
    }

    /**
     * Bulk Delete Data
     *
     * @return Collection
     */
    public function bulkDelete(array $ids, string $key = '')
    {
        if (empty($key)) {
            $key = $this->key;
        }

        return $this->model->whereIn($key, $ids)->delete();
    }

    public function detail(string $id = '', string $select = '*', string $where = '', array $relation = [], array $whereRole = [])
    {
        $query = $this->model->query();

        $query->selectRaw($select);

        if (! empty($relation)) {
            $query->with($relation);
        }

        if (! empty($where)) {
            $query->whereRaw($where);
        }

        if (! empty($whereRole)) {
            $query->role($whereRole);
        }

        if (! empty($id) && empty($where)) {
            $query->where('id', $id);
        }

        return $query->first();
    }
}
