<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('document_sequences')) {
            Schema::create('document_sequences', function (Blueprint $table) {
                $table->id();
                $table->string('document_type', 32);
                $table->string('scope_key', 32);
                $table->string('prefix', 32);
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamps();

                $table->unique(['document_type', 'scope_key'], 'document_sequences_type_scope_unique');
            });
        }

        if (!Schema::hasTable('sales_invoices')) {
            Schema::create('sales_invoices', function (Blueprint $table) {
                $table->id();
                $table->string('invoice_number', 64)->nullable()->unique();
                $table->foreignId('order_id')
                    ->nullable()
                    ->unique('sales_invoices_order_id_unique')
                    ->constrained('orders')
                    ->restrictOnDelete();
                $table->enum('status', ['draft', 'issued', 'cancelled', 'void'])->default('issued')->index();
                $table->string('order_number_snapshot', 64)->nullable()->index();
                $table->string('order_source', 32)->default('online');
                $table->string('customer_name');
                $table->string('customer_email')->nullable();
                $table->string('customer_phone', 50)->nullable();
                $table->json('shipping_address')->nullable();
                $table->json('billing_address')->nullable();
                $table->decimal('subtotal', 12, 2)->default(0);
                $table->decimal('discount_amount', 12, 2)->default(0);
                $table->decimal('tax_amount', 12, 2)->default(0);
                $table->decimal('shipping_amount', 12, 2)->default(0);
                $table->decimal('total_amount', 12, 2)->default(0);
                $table->string('currency', 10)->default('BDT');
                $table->string('payment_status_snapshot', 50)->nullable();
                $table->string('payment_method', 50)->nullable();
                $table->timestamp('issued_at')->nullable()->index();
                $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('void_reason')->nullable();
                $table->text('notes')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('sales_invoice_items')) {
            Schema::create('sales_invoice_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sales_invoice_id')
                    ->constrained('sales_invoices')
                    ->cascadeOnDelete();
                $table->foreignId('order_item_id')
                    ->nullable()
                    ->constrained('order_items')
                    ->nullOnDelete();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->unsignedBigInteger('variant_id')->nullable();
                $table->string('sku')->nullable();
                $table->string('product_name');
                $table->string('variant_name')->nullable();
                $table->json('variant_attributes')->nullable();
                $table->integer('quantity')->default(1);
                $table->decimal('unit_price', 12, 2)->default(0);
                $table->decimal('discount_amount', 12, 2)->default(0);
                $table->decimal('tax_amount', 12, 2)->default(0);
                $table->decimal('total_price', 12, 2)->default(0);
                $table->timestamps();
            });
        }

        // Non-destructive historical backfill: preserve exact legacy INV-000xxx identifiers
        // and financial snapshots for pre-existing orders without touching the orders table.
        if (Schema::hasTable('orders') && Schema::hasTable('sales_invoices')) {
            $now = now();
            DB::table('orders')
                ->orderBy('id')
                ->chunkById(100, function ($orders) use ($now) {
                    foreach ($orders as $order) {
                        $exists = DB::table('sales_invoices')->where('order_id', $order->id)->exists();
                        if ($exists) {
                            continue;
                        }

                        $legacyInvoiceNumber = 'INV-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
                        $isCancelled = ($order->order_status === 'cancelled') || ($order->deleted_at !== null);
                        $status = $isCancelled ? 'cancelled' : 'issued';

                        $invoiceId = DB::table('sales_invoices')->insertGetId([
                            'invoice_number' => $legacyInvoiceNumber,
                            'order_id' => $order->id,
                            'status' => $status,
                            'order_number_snapshot' => $order->order_number,
                            'order_source' => $order->order_source ?? 'online',
                            'customer_name' => $order->customer_name ?? 'Customer',
                            'customer_email' => $order->customer_email,
                            'customer_phone' => $order->customer_phone,
                            'shipping_address' => $order->shipping_address,
                            'billing_address' => $order->billing_address,
                            'subtotal' => $order->subtotal ?? 0,
                            'discount_amount' => $order->discount_amount ?? 0,
                            'tax_amount' => $order->tax_amount ?? 0,
                            'shipping_amount' => $order->shipping_amount ?? 0,
                            'total_amount' => $order->total_amount ?? 0,
                            'currency' => 'BDT',
                            'payment_status_snapshot' => $order->payment_status ?? 'pending',
                            'payment_method' => $order->payment_method,
                            'issued_at' => $order->created_at ?? $now,
                            'issued_by_user_id' => $order->cashier_user_id ?? $order->user_id,
                            'cancelled_at' => $isCancelled ? ($order->deleted_at ?? $order->updated_at ?? $now) : null,
                            'void_reason' => $isCancelled ? 'Preserved historical cancelled/archived order state' : null,
                            'notes' => $order->notes,
                            'metadata' => json_encode(['backfilled' => true, 'legacy_format' => true]),
                            'created_at' => $order->created_at ?? $now,
                            'updated_at' => $order->updated_at ?? $now,
                        ]);

                        $items = DB::table('order_items')->where('order_id', $order->id)->get();
                        $invoiceItemRows = [];
                        foreach ($items as $item) {
                            $invoiceItemRows[] = [
                                'sales_invoice_id' => $invoiceId,
                                'order_item_id' => $item->id,
                                'product_id' => $item->product_id,
                                'variant_id' => $item->variant_id,
                                'sku' => $item->product_sku,
                                'product_name' => $item->product_name ?? 'Product',
                                'variant_name' => $item->variant_name,
                                'variant_attributes' => $item->variant_attributes,
                                'quantity' => $item->quantity ?? 1,
                                'unit_price' => $item->unit_price ?? 0,
                                'discount_amount' => $item->discount_amount ?? 0,
                                'tax_amount' => $item->tax_amount ?? 0,
                                'total_price' => $item->total_price ?? 0,
                                'created_at' => $item->created_at ?? $now,
                                'updated_at' => $item->updated_at ?? $now,
                            ];
                        }

                        if (!empty($invoiceItemRows)) {
                            DB::table('sales_invoice_items')->insert($invoiceItemRows);
                        }
                    }
                });

            // Initialize independent sequence rows for current year
            $year = (string) now()->year;
            $orderPrefix = 'ORD-' . $year . '-';
            $maxOrderSeq = 0;
            $existingSeqNumbers = DB::table('orders')
                ->where('order_number', 'like', $orderPrefix . '%')
                ->pluck('order_number');
            foreach ($existingSeqNumbers as $num) {
                $suffix = substr($num, strlen($orderPrefix));
                if (preg_match('/^\d{6,}$/', $suffix)) {
                    $maxOrderSeq = max($maxOrderSeq, (int) $suffix);
                }
            }

            DB::table('document_sequences')->insertOrIgnore([
                [
                    'document_type' => 'order',
                    'scope_key' => $year,
                    'prefix' => $orderPrefix,
                    'last_number' => $maxOrderSeq,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'document_type' => 'sales_invoice',
                    'scope_key' => $year,
                    'prefix' => 'INV-' . $year . '-',
                    'last_number' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_invoice_items');
        Schema::dropIfExists('sales_invoices');
        Schema::dropIfExists('document_sequences');
    }
};
