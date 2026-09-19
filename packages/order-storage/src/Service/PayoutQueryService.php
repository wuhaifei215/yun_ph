<?php

namespace OrderStorage\Service;

use OrderStorage\Consistency;
use OrderStorage\Contract\PayoutRepositoryInterface;
use OrderStorage\ValueObject\PayoutQueryCriteria;

final class PayoutQueryService
{
    private $repository;

    public function __construct(PayoutRepositoryInterface $repository)
    {
        $this->repository = $repository;
    }

    public function findForUser($orderId, $authenticatedUserId, $allowReplica = false)
    {
        return $this->repository->findBySystemOrderId(
            $orderId,
            $this->requireTenantId($authenticatedUserId),
            $allowReplica ? Consistency::EVENTUAL : Consistency::STRONG
        );
    }

    public function findForAdmin($orderId, $allowReplica = false)
    {
        return $this->repository->findBySystemOrderId(
            $orderId,
            null,
            $allowReplica ? Consistency::EVENTUAL : Consistency::STRONG
        );
    }

    public function findForUserByMerchantOrderIdOnDate(
        $outTradeNo,
        $date,
        $authenticatedUserId,
        $allowReplica = false
    ) {
        return $this->repository->findByMerchantOrderIdOnDate(
            $this->requireTenantId($authenticatedUserId),
            $outTradeNo,
            $date,
            $allowReplica ? Consistency::EVENTUAL : Consistency::STRONG
        );
    }

    public function searchForUser(
        PayoutQueryCriteria $criteria,
        $authenticatedUserId,
        $cursor = null,
        $limit = 20
    ) {
        return $this->repository->search(
            $criteria->withTenantId($this->requireTenantId($authenticatedUserId)),
            $cursor,
            $limit,
            Consistency::EVENTUAL
        );
    }

    public function searchForAdmin(PayoutQueryCriteria $criteria, $cursor = null, $limit = 20)
    {
        return $this->repository->search($criteria, $cursor, $limit, Consistency::EVENTUAL);
    }

    public function findPendingQueryCandidatesForAdmin(PayoutQueryCriteria $criteria, $limit = 100)
    {
        return $this->repository->findPendingQueryCandidates($criteria, $limit);
    }

    private function requireTenantId($tenantId)
    {
        if (!is_numeric($tenantId) || (int) $tenantId <= 0) {
            throw new \InvalidArgumentException('Authenticated user id is required');
        }
        return (int) $tenantId;
    }
}
