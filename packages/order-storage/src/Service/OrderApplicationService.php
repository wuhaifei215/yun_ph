<?php

namespace OrderStorage\Service;

use OrderStorage\Contract\OrderRepositoryInterface;
use OrderStorage\WriteMode;

final class OrderApplicationService
{
    private $repository;
    private $writeMode;

    public function __construct(OrderRepositoryInterface $repository, $writeMode = null)
    {
        $this->repository = $repository;
        $this->writeMode = WriteMode::resolve($writeMode);
    }

    public function create(array $orderData)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->create($orderData);
    }

    public function transitionStatus($orderId, $expectedStatus, $targetStatus, array $changes = array())
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->updateStatus(
            $orderId,
            $expectedStatus,
            $targetStatus,
            $changes
        );
    }
}
