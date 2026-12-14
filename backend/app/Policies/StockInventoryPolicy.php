<?php

namespace App\Policies;

use App\Models\StockInventory;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

class StockInventoryPolicy
{
    private const DENIED = 'Seuls le propriétaire, les administrateurs et les gestionnaires de stock peuvent gérer les inventaires.';

    public function viewAny(User $user): Response
    {
        return $this->manage();
    }

    public function view(User $user, StockInventory $inventory): Response
    {
        return $this->manage();
    }

    public function create(User $user): Response
    {
        return $this->manage();
    }

    public function update(User $user, StockInventory $inventory): Response
    {
        return $this->manage();
    }

    public function delete(User $user, StockInventory $inventory): Response
    {
        return $this->manage();
    }

    private function manage(): Response
    {
        return app(CurrentTenant::class)->role()->canManageStock()
            ? Response::allow()
            : Response::deny(self::DENIED);
    }
}