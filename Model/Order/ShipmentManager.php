<?php
/**
 * Copyright © MageWorx. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types = 1);

namespace MageWorx\OrderEditorInventory\Model\Order;

use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Registry;
use Magento\InventorySalesApi\Model\GetSkuFromOrderItemInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface as OriginalOrderRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterfaceFactory as OriginalOrderRepositoryInterfaceFactory;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order as OriginalOrder;
use Magento\Sales\Model\Order\Shipment;
use Magento\Shipping\Controller\Adminhtml\Order\ShipmentLoaderFactory;
use MageWorx\OrderEditor\Api\OrderItemRepositoryInterface;
use MageWorx\OrderEditor\Api\OrderRepositoryInterface;
use MageWorx\OrderEditor\Api\ShipmentManagerInterface;
use MageWorx\OrderEditor\Helper\Data as Helper;
use MageWorx\OrderEditor\Model\Config\Source\Shipments\UpdateMode;
use MageWorx\OrderEditor\Model\Order;
use MageWorx\OrderEditor\Model\Order\Item\Quantity\ItemQuantitiesResolver;
use MageWorx\OrderEditor\Model\StockDebugLogger;
use MageWorx\OrderEditorInventory\Api\StockQtyManagerInterface;

/**
 * Class ShipmentManager
 *
 * Add or remove shipments for the order after edit
 */
class ShipmentManager implements ShipmentManagerInterface
{
    /**
     * @var Helper
     */
    private $helperData;

    /**
     * @var ShipmentLoaderFactory
     */
    private $shipmentLoaderFactory;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var OrderItemRepositoryInterface
     */
    private $orderItemRepository;

    /**
     * @var OrderPaymentRepositoryInterface
     */
    private $orderPaymentRepository;

    /**
     * @var TransactionFactory
     */
    private $transactionFactory;

    /**
     * @var Registry
     */
    private $registry;

    /**
     * @var OriginalOrderRepositoryInterface
     */
    private $originalOrderRepository;

    /**
     * @var OriginalOrderRepositoryInterfaceFactory
     */
    private $originalOrderRepositoryFactory;

    /**
     * @var array
     */
    private $processedItems = [];

    /**
     * @var ShipmentRepositoryInterface
     */
    private $shipmentRepository;

    /**
     * @var StockQtyManagerInterface
     */
    private $stockQtyManager;

    /**
     * @var GetSkuFromOrderItemInterface
     */
    private $getSkuFromOrderItem;

    /**
     * @var StockDebugLogger
     */
    private $stockDebugLogger;

    /**
     * @var ItemQuantitiesResolver
     */
    private ItemQuantitiesResolver $itemQuantitiesResolver;

    /**
     * ShipmentManager constructor.
     *
     * @param Helper $helperData
     * @param Registry $registry
     * @param TransactionFactory $transactionFactory
     * @param ShipmentLoaderFactory $shipmentLoaderFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param ShipmentRepositoryInterface $shipmentRepository
     * @param OrderItemRepositoryInterface $orderItemRepository
     * @param OrderPaymentRepositoryInterface $orderPaymentRepository
     * @param OriginalOrderRepositoryInterface $originalOrderRepository
     * @param OriginalOrderRepositoryInterfaceFactory $originalOrderRepositoryFactory
     * @param StockQtyManagerInterface $stockQtyManager
     * @param GetSkuFromOrderItemInterface $getSkuFromOrderItem
     * @param StockDebugLogger $stockDebugLogger
     * @param ItemQuantitiesResolver $itemQuantitiesResolver
     */
    public function __construct(
        Helper                                  $helperData,
        Registry                                $registry,
        TransactionFactory                      $transactionFactory,
        ShipmentLoaderFactory                   $shipmentLoaderFactory,
        OrderRepositoryInterface                $orderRepository,
        ShipmentRepositoryInterface             $shipmentRepository,
        OrderItemRepositoryInterface            $orderItemRepository,
        OrderPaymentRepositoryInterface         $orderPaymentRepository,
        OriginalOrderRepositoryInterface        $originalOrderRepository,
        OriginalOrderRepositoryInterfaceFactory $originalOrderRepositoryFactory,
        StockQtyManagerInterface                $stockQtyManager,
        GetSkuFromOrderItemInterface            $getSkuFromOrderItem,
        StockDebugLogger                        $stockDebugLogger,
        ItemQuantitiesResolver                  $itemQuantitiesResolver
    ) {
        $this->helperData                     = $helperData;
        $this->registry                       = $registry;
        $this->shipmentLoaderFactory          = $shipmentLoaderFactory;
        $this->transactionFactory             = $transactionFactory;
        $this->orderRepository                = $orderRepository;
        $this->shipmentRepository             = $shipmentRepository;
        $this->orderItemRepository            = $orderItemRepository;
        $this->orderPaymentRepository         = $orderPaymentRepository;
        $this->originalOrderRepository        = $originalOrderRepository;
        $this->originalOrderRepositoryFactory = $originalOrderRepositoryFactory;
        $this->stockQtyManager                = $stockQtyManager;
        $this->getSkuFromOrderItem            = $getSkuFromOrderItem;
        $this->stockDebugLogger               = $stockDebugLogger;
        $this->itemQuantitiesResolver         = $itemQuantitiesResolver;
    }

    /**
     * @inheritDoc
     * @throws LocalizedException
     */
    public function updateShipmentsOnOrderEdit(
        Order $order
    ): Order {
        if ($order->hasShipments()) {
            $mode = $this->helperData->getUpdateShipmentMode();
            // Older Order Editor versions do not track SKU changes separately.
            if ($mode === UpdateMode::MODE_UPDATE_ADD && method_exists($order, 'hasShipmentChanges')
                && !$order->hasShipmentChanges()
            ) {
                return $order;
            }
            $this->stockDebugLogger->open('ShipmentManager::updateShipmentsOnOrderEdit', [
                'order_id' => (int)$order->getId(),
                'mode'     => $mode,
            ]);
            $itemsBySourceCode = [];
            foreach ($order->getShipmentsCollection() as $shipment) {
                // Unregister by key to prevent exceptions (@see body of the load method)
                $this->registry->unregister('current_shipment');
                // Need to reload order registry in order repository
                $newOrderRepo  = $this->originalOrderRepositoryFactory->create();
                $shipment      = $this->shipmentLoaderFactory->create(['orderRepository' => $newOrderRepo])
                                                             ->setOrderId($order->getId())
                                                             ->setShipmentId($shipment->getId())
                                                             ->load();
                $shipmentItems = $shipment->getItems();
                $sourceCode    = $shipment->getExtensionAttributes()->getSourceCode();
                foreach ($shipmentItems as $shipmentItem) {
                    $orderItemId = $shipmentItem->getOrderItemId();
                    $orderItem   = $order->getItemById($orderItemId);

                    if (!$orderItem) {
                        continue;
                    }

                    $sku       = $this->getSkuFromOrderItem->execute($orderItem);
                    $qtyToShip = $this->itemQuantitiesResolver->resolve($orderItem)->kept();
                    /* 👆 Already shipped items should not be shipped one more time */

                    $itemsBySourceCode[$sourceCode][$orderItemId] = [
                        'qtyBeforeRemove' => $shipmentItem->getQty(),
                        'isManageStock'   => true,
                        'initialize'      => true,
                        'orderItemId'     => $orderItemId,
                        'product'         => $orderItem->getProductId(),
                        'qtyToShip'       => $qtyToShip,
                        'sku'             => $sku,
                        'orderItem'       => $orderItem
                    ];
                }
            }

            switch ($mode) {
                case UpdateMode::MODE_UPDATE_ADD:
                    if (!$this->isOrderTotalIncreased($order)) {
                        $this->removeAllShipments($order);
                    }
                    $this->createShipmentForOrder($order, $itemsBySourceCode);
                    break;
                case UpdateMode::MODE_UPDATE_REBUILD:
                    $this->removeAllShipments($order);
                    $this->createShipmentForOrder($order, $itemsBySourceCode);
                    break;
                case UpdateMode::MODE_UPDATE_NOTHING:
                    // "Do not touch" — shipments are left exactly as they are (the
                    // historical record of what was physically shipped). Stock return
                    // on a decrease/removal is owned by the credit memo (back_to_stock).
                    // Deleting shipments here would contradict the mode and, via
                    // cancelShipment, double-move stock. (Matches the base non-MSI
                    // ShipmentManager, whose NOTHING branch is a plain no-op.)
                    break;
            }

            $this->stockDebugLogger->close('shipments updated');
        }

        return $order;
    }

    /**
     * @param Order $order
     * @return bool
     */
    private function isOrderTotalIncreased(Order $order): bool
    {
        return ($order->hasItemsWithIncreasedQty() || $order->hasAddedItems())
            && (!$order->hasItemsWithDecreasedQty() && !$order->hasRemovedItems());
    }

    /**
     * @param Order $order
     * @return void
     * @throws LocalizedException
     */
    private function removeAllShipments(Order $order): void
    {
        $shipments = $order->getShipmentsCollection();
        // Shared per-order-item budget so the total returned across ALL cancelled
        // shipments equals the still-shippable qty (Add-new-shipment mode can leave
        // several shipments; capping each at the full qtyToShip would over-return).
        $remainingByOrderItem = [];
        /** @var Shipment $shipment */
        foreach ($shipments as $shipment) {
            // Unregister by key to prevent exceptions (@see body of the load method)
            $this->registry->unregister('current_shipment');
            // Need to reload order registry in order repository
            $newOrderRepo = $this->originalOrderRepositoryFactory->create();
            $shipment     = $this->shipmentLoaderFactory->create(['orderRepository' => $newOrderRepo])
                                                        ->setOrderId($order->getId())
                                                        ->setShipmentId($shipment->getId())
                                                        ->load();

            $this->stockDebugLogger->log('cancel + delete shipment', [
                'shipment_id' => (int)$shipment->getId(),
                'source_code' => $shipment->getExtensionAttributes()
                    ? $shipment->getExtensionAttributes()->getSourceCode()
                    : null,
                'items'       => count($shipment->getAllItems()),
            ]);

            $this->stockQtyManager->cancelShipment($shipment, $remainingByOrderItem);

            $this->shipmentRepository->delete($shipment);
        }

        $orderItems = $order->getItems();
        foreach ($orderItems as $orderItem) {
            $orderItem->setQtyShipped(0);
            $this->orderItemRepository->save($orderItem);
        }

        $state = OriginalOrder::STATE_PROCESSING;

        $order->setState($state);
        $this->orderRepository->save($order);

        // Need to reload items in order after update
        $order->setItems(null) && $order->getItems();

        $payment = $order->getPayment();
        $payment->setShippingCaptured(0)
                ->setBaseShippingCaptured(0)
                ->setShippingRefunded(0)
                ->setBaseShippingRefunded(0);

        $this->orderPaymentRepository->save($payment);
    }

    /**
     * @param Order $order
     * @param array $itemsBySourceCode
     * @return void
     * @throws LocalizedException
     */
    protected function createShipmentForOrder(
        Order $order,
        array                             $itemsBySourceCode = []
    ): void {
        if ($order->canShip()) {
            foreach ($itemsBySourceCode as $sourceCode => $items) {
                $data = $this->getShipmentData($order, $sourceCode, $items);
                $this->stockDebugLogger->log('create new shipment', [
                    'source_code' => $sourceCode,
                    'items'       => $data['items'] ?? [],
                ]);
                // Unregister by key to prevent exceptions (@see body of the load method)
                $this->registry->unregister('current_shipment');
                // Need to reload order registry in order repository
                $newOrderRepo = $this->originalOrderRepositoryFactory->create();
                $shipment     = $this->shipmentLoaderFactory->create(['orderRepository' => $newOrderRepo])
                                                            ->setOrderId($order->getId())
                                                            ->setShipment($data)
                                                            ->load();

                if (!$shipment) {
                    throw new LocalizedException(__('Can not create shipment'));
                }

                // Set original source code
                $shipment->getExtensionAttributes()->setSourceCode($sourceCode);
                $shipment->register();

                $transaction = $this->transactionFactory->create();
                $transaction->addObject($shipment)->addObject($shipment->getOrder())->save();
            }
        }
    }

    /**
     * @inheritdoc
     */
    private function getShipmentData(
        Order $order,
        string                            $sourceCode,
        array                             $items
    ): array {
        $shipmentItems = [];
        foreach ($items as $item) {
            $orderItemId = $item['orderItemId'];
            if (empty($item['sources'])) {
                $shipmentItems['items'][$orderItemId] = $item['qtyToShip'];
                continue;
            }
            $orderItemId = $item['orderItemId'];
            foreach ($item['sources'] as $source) {
                if ($source['sourceCode'] == $sourceCode) {
                    $qty = ($shipmentItems[$orderItemId] ?? 0) + (float)$source['qtyToDeduct'];

                    $shipmentItems['items'][$orderItemId] = $qty;
                }
            }
        }

        return count($shipmentItems) > 0 ? $shipmentItems : [];
    }
}
