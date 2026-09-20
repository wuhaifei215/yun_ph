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

    public function acquireSubmissionLock($orderId, $lockTime = null)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->acquireSubmissionLock(
            $orderId,
            $lockTime === null ? time() : (int) $lockTime
        );
    }

    public function finishSubmissionAttempt($orderId, $submitted, $attemptedAt = null)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->finishSubmissionAttempt(
            $orderId,
            (bool) $submitted,
            $attemptedAt === null ? time() : (int) $attemptedAt
        );
    }

    public function releaseSubmissionLock($orderId)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->releaseSubmissionLock($orderId);
    }

    public function releaseExpiredSubmissionLock($orderId, $expiredBefore)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->releaseExpiredSubmissionLock(
            $orderId,
            (int) $expiredBefore
        );
    }

    public function recordQueryAttempt($orderId, $maximumAttempts)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->recordQueryAttempt($orderId, $maximumAttempts);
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

    public function recordSkippedSubmissionAttempt($orderId, $attemptedAt = null)
    {
        WriteMode::requireLegacy($this->writeMode);
        return $this->repository->recordSkippedSubmissionAttempt(
            $orderId,
            $attemptedAt === null ? time() : (int) $attemptedAt
        );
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
