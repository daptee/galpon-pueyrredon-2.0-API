<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Budget extends Model
{
    protected $fillable = [
        'id_budget',
        'id_client',
        'client_name',
        'client_mail',
        'client_phone',
        'id_place',
        'id_transportation',
        'date_event',
        'time_event',
        'days',
        'quoted_days',
        'total_price_products',
        'client_bonification',
        'client_bonification_edited',
        'total_bonification',
        'transportation_cost',
        'transportation_cost_edited',
        'subtotal',
        'iva',
        'total',
        'version_number',
        'id_budget_status',
        'products_has_stock',
        'products_has_prices',
        'observations',
        'volume',
        'id_client_place_transport_price',
        'id_client_place_transport_price_item',
    ];

    public $timestamps = true;

    public function budgetStatus()
    {
        return $this->belongsTo(BudgetStatus::class, 'id_budget_status');
    }

    public function audith()
    {
        return $this->hasMany(BudgetAudith::class, 'id_budget');
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'id_client');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'id_place');
    }

    public function transportation()
    {
        return $this->belongsTo(Transportation::class, 'id_transportation');
    }

    public function budgetProducts()
    {
        return $this->hasMany(BudgetProducts::class, 'id_budget');
    }

    public function budgetDeliveryData()
    {
        return $this->hasOne(BudgetDeliveryData::class, 'id_budget')->latest('id');
    }

    public function logisticsSheet()
    {
        return $this->hasOne(LogisticsSheet::class, 'id_budget');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'id_budget');
    }

    public function productUseStock()
    {
        return $this->hasMany(ProductUseStock::class, 'id_budget');
    }

    public function parent()
    {
        return $this->belongsTo(Budget::class, 'id_budget');
    }

    public function children()
    {
        return $this->hasMany(Budget::class, 'id_budget');
    }

    public function budgets()
    {
        return $this->children()->with(['client', 'place', 'budgetStatus', 'budgets']);
    }

    public function clientPlaceTransportPrice()
    {
        return $this->belongsTo(ClientPlaceTransportPrice::class, 'id_client_place_transport_price');
    }

    public function clientPlaceTransportPriceItem()
    {
        return $this->belongsTo(ClientPlaceTransportPriceItem::class, 'id_client_place_transport_price_item');
    }

}
