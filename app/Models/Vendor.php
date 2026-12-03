<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class Vendor extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'vendor_code',
        'name',
        'company_name',
        'contact_person',
        'phone',
        'email',
        'address',
        'city',
        'tax_number',
        'payment_terms',
        'notes',
        'status',
        'created_by_user_id',
    ];

    protected static function booted(): void
    {
        static::deleting(function (Vendor $vendor) {
            if ($vendor->hasFinancialHistory()) {
                throw new LogicException(
                    "Vendor {$vendor->vendor_code} has procurement or financial history and cannot be deleted; set status to 'inactive' instead."
                );
            }
        });
    }

    public function hasFinancialHistory(): bool
    {
        return $this->purchaseOrders()->exists()
            || $this->goodsReceipts()->exists()
            || $this->supplierInvoices()->exists()
            || $this->supplierPayments()->exists()
            || $this->purchaseReturns()->exists()
            || $this->supplierAdjustments()->exists()
            || $this->expenses()->exists();
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    public function supplierAdjustments(): HasMany
    {
        return $this->hasMany(SupplierAdjustment::class);
    }

    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function vendorProducts(): HasMany
    {
        return $this->hasMany(VendorProduct::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function priceHistories(): HasMany
    {
        return $this->hasMany(VendorPriceHistory::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'payee_vendor_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
