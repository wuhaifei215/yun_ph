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

    public function transitionQueryLock($orderId, $expectedQueryState, $targetQueryState)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->transitionQueryLock(
            $orderId,
            (int) $expectedQueryState,
            (int) $targetQueryState
        );
    }

    public function recordReissueAttempt($orderId, $maximumAttempts, $minimumLastAttempt)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->recordReissueAttempt(
            $orderId,
            (int) $maximumAttempts,
            (int) $minimumLastAttempt
        );
    }

    public function lockForBalanceChange($orderId, array $allowedPaymentStatuses, $expectedLockStatus)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->findBySystemOrderIdForUpdate(
            $orderId,
            $allowedPaymentStatuses,
            $expectedLockStatus
        );
    }

    public function transitionLockStatus(
        $orderId,
        array $allowedPaymentStatuses,
        $expectedLockStatus,
        $targetLockStatus
    ) {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->updateLockStatus(
            $orderId,
            $allowedPaymentStatuses,
            $expectedLockStatus,
            $targetLockStatus
        );
    }
}
