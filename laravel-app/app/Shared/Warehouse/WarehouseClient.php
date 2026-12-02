<?php

namespace App\Shared\Warehouse;

use Grpc\BaseStub;
use Warehouse\V1\GetStockRequest;
use Warehouse\V1\GetStockResponse;
use Warehouse\V1\ReleaseStockRequest;
use Warehouse\V1\ReleaseStockResponse;
use Warehouse\V1\ReserveStockRequest;
use Warehouse\V1\ReserveStockResponse;
use Warehouse\V1\SetStockRequest;
use Warehouse\V1\SetStockResponse;

class WarehouseClient extends BaseStub
{
    public function GetStock(GetStockRequest $argument, array $metadata = [], array $options = [])
    {
        return $this->_simpleRequest('/warehouse.v1.Warehouse/GetStock', $argument,
            [GetStockResponse::class, 'decode'], $metadata, $options);
    }

    public function ReserveStock(ReserveStockRequest $argument, array $metadata = [], array $options = [])
    {
        return $this->_simpleRequest('/warehouse.v1.Warehouse/ReserveStock', $argument,
            [ReserveStockResponse::class, 'decode'], $metadata, $options);
    }

    public function ReleaseStock(ReleaseStockRequest $argument, array $metadata = [], array $options = [])
    {
        return $this->_simpleRequest('/warehouse.v1.Warehouse/ReleaseStock', $argument,
            [ReleaseStockResponse::class, 'decode'], $metadata, $options);
    }

    public function SetStock(SetStockRequest $argument, array $metadata = [], array $options = [])
    {
        return $this->_simpleRequest('/warehouse.v1.Warehouse/SetStock', $argument,
            [SetStockResponse::class, 'decode'], $metadata, $options);
    }
}
