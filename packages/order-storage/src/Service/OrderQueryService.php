<?php

namespace OrderStorage\Service;

use OrderStorage\Consistency;
use OrderStorage\Contract\OrderRepositoryInterface;
use OrderStorage\ValueObject\OrderQueryCriteria;

final class OrderQueryService
{
    private $repository;

    public function __construct(OrderRepositoryInterface $repository)
    {
        $this->repository = $repository;
    }

    public function findForMerchant($orderId, $authenticatedMerchantId, $allowReplica = false)
    {
        return $this->repository->findBySystemOrderId(
            $orderId,
            $this->requireTenantId($authenticatedMerchantId),
            $allowReplica ? Consistency::EVENTUAL : Consistency::STRONG
        );
    }

    public function searchForMerchant(
        OrderQueryCriteria $criteria,
        $authenticatedMerchantId,
        $cursor = null,
        $limit = 20
    ) {
        return $this->repository->search(
            $criteria->withTenantId($this->requireTenantId($authenticatedMerchantId)),
            $cursor,
            $limit,
            Consistency::EVENTUAL
        );
    }

    public function searchForAdmin(OrderQueryCriteria $criteria, $cursor = null, $limit = 20)
    {
        return $this->repository->search($criteria, $cursor, $limit, Consistency::EVENTUAL);
    }

    public function findForAdmin($orderId, $allowReplica = false)
    {
        return $this->repository->findBySystemOrderId(
            $orderId,
            null,
            $allowReplica ? Consistency::EVENTUAL : Consistency::STRONG
        );
    }

    public function findPendingQueryCandidatesForAdmin(OrderQueryCriteria $criteria, $limit = 100)
    {
        return $this->repository->findPendingQueryCandidates($criteria, $limit);
    }

    public function findForMerchantByMerchantOrderIdOnDate(
        $outTradeId,
        $date,
        $authenticatedMerchantId,
        $allowReplica = false
    ) {
        return $this->repository->findByMerchantOrderIdOnDate(
            $this->requireTenantId($authenticatedMerchantId),
            $outTradeId,
            $date,
            $allowReplica ? Consistency::EVENTUAL : Consistency::STRONG
        );
    }

    private function requireTenantId($tenantId)
    {
        if (!is_numeric($tenantId) || (int) $tenantId <= 0) {
            throw new \InvalidArgumentException('Authenticated merchant id is required');
        }
        return (int) $tenantId;
    }
}
