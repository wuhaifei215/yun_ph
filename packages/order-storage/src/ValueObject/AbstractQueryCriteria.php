<?php

namespace OrderStorage\ValueObject;

abstract class AbstractQueryCriteria
{
    const MAX_RANGE_DAYS = 31;

    private $startDate;
    private $endDate;
    private $tenantId;
    private $filters;
    private $fields;

    public function __construct($startDate, $endDate, $tenantId = null, array $filters = array(), array $fields = array())
    {
        $this->startDate = $this->normalizeDate($startDate, 'start date');
        $this->endDate = $this->normalizeDate($endDate, 'end date');
        $this->assertRange();
        $this->tenantId = $this->normalizeTenantId($tenantId);
        $this->filters = $this->filterAllowedFilters($filters);
        $this->fields = $this->filterAllowedFields($fields);
    }

    abstract protected function allowedFilters();

    abstract protected function defaultFields();

    abstract protected function allowedFields();

    abstract public function withTenantId($tenantId);

    public function startDate()
    {
        return $this->startDate;
    }

    public function endDate()
    {
        return $this->endDate;
    }

    public function tenantId()
    {
        return $this->tenantId;
    }

    public function filters()
    {
        return $this->filters;
    }

    public function fields()
    {
        return $this->fields;
    }

    public function rangeDays()
    {
        $start = new \DateTimeImmutable($this->startDate . ' 00:00:00');
        $end = new \DateTimeImmutable($this->endDate . ' 00:00:00');
        return (int) $start->diff($end)->days + 1;
    }

    protected function copyArguments($tenantId)
    {
        return array($this->startDate, $this->endDate, $tenantId, $this->filters, $this->fields);
    }

    private function normalizeDate($value, $label)
    {
        $value = trim((string) $value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('Invalid ' . $label);
        }

        return $value;
    }

    private function assertRange()
    {
        $start = new \DateTimeImmutable($this->startDate . ' 00:00:00');
        $end = new \DateTimeImmutable($this->endDate . ' 00:00:00');
        if ($end < $start) {
            throw new \InvalidArgumentException('End date must not be earlier than start date');
        }

        if (((int) $start->diff($end)->days + 1) > self::MAX_RANGE_DAYS) {
            throw new \InvalidArgumentException('Online query supports at most 31 natural days');
        }
    }

    private function normalizeTenantId($tenantId)
    {
        if ($tenantId === null || $tenantId === '') {
            return null;
        }

        if (!is_numeric($tenantId) || (int) $tenantId <= 0) {
            throw new \InvalidArgumentException('Tenant id must be a positive integer');
        }

        return (int) $tenantId;
    }

    private function filterAllowedFilters(array $filters)
    {
        $allowed = array_flip($this->allowedFilters());
        $result = array();
        foreach ($filters as $name => $value) {
            if (!isset($allowed[$name])) {
                throw new \InvalidArgumentException('Unsupported query filter: ' . $name);
            }
            $result[$name] = $value;
        }

        return $result;
    }

    private function filterAllowedFields(array $fields)
    {
        if (!$fields) {
            return $this->defaultFields();
        }

        $allowed = array_flip($this->allowedFields());
        $result = array();
        foreach ($fields as $field) {
            if (!is_string($field) || !isset($allowed[$field])) {
                throw new \InvalidArgumentException('Unsupported query field');
            }
            if (!in_array($field, $result, true)) {
                $result[] = $field;
            }
        }

        return $result;
    }
}
