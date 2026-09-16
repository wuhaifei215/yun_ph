<?php

namespace OrderStorage\Service;

use OrderStorage\Contract\PayoutRepositoryInterface;
use OrderStorage\WriteMode;

final class PayoutApplicationService
{
    private $repository;
    private $writeMode;

    public function __construct(PayoutRepositoryInterface $repository, $writeMode = null)
    {
        $this->repository = $repository;
        $this->writeMode = WriteMode::resolve($writeMode);
    }

    public function create(array $payoutData)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->create($payoutData);
    }

    public function createMany(array $payoutRows)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->createMany($payoutRows);
    }

    public function recordThirdPartyOrderId($orderId, $thirdPartyOrderId)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->updateThirdPartyOrderId($orderId, $thirdPartyOrderId);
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

    public function lockForStatusChange($orderId, array $allowedStatuses)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->findBySystemOrderIdForUpdate($orderId, $allowedStatuses);
    }

    public function transitionStatusFromAllowed(
        $orderId,
        array $expectedStatuses,
        $targetStatus,
        array $changes = array()
    ) {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->updateStatusFromAllowed(
            $orderId,
            $expectedStatuses,
            $targetStatus,
            $changes
        );
    }
}
