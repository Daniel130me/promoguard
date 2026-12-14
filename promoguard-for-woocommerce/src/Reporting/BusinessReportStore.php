<?php
/**
 * Business-report persistence contract.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Reporting;

/** Reads currency-safe, bounded report facts from PromoGuard-owned ledgers. */
interface BusinessReportStore {
	/**
	 * Aggregate promotion movements by currency.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 * @return array<int,array<string,int|string>>
	 */
	public function financials( BusinessReportFilter $filter ): array;

	/**
	 * Aggregate current store-credit liabilities by currency.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 * @return array<int,array<string,string>>
	 */
	public function liabilities( BusinessReportFilter $filter ): array;

	/**
	 * Aggregate daily promotion movements.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 * @return array<int,array<string,int|string>>
	 */
	public function trend( BusinessReportFilter $filter ): array;

	/**
	 * Count customers and orders reached by currency.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 * @return array<int,array{currency:string,unique_customers:int,assisted_orders:int}>
	 */
	public function reach( BusinessReportFilter $filter ): array;

	/**
	 * Return an ascending bounded page of assisted order IDs.
	 *
	 * @param BusinessReportFilter $filter         Validated report filters.
	 * @param int                  $after_order_id Exclusive cursor.
	 * @param int                  $limit          Maximum result count.
	 * @return int[]
	 */
	public function order_ids_after( BusinessReportFilter $filter, int $after_order_id, int $limit ): array;

	/**
	 * Return one bounded customer-performance page.
	 *
	 * @param BusinessReportFilter $filter   Validated report filters.
	 * @param int                  $page     One-based page number.
	 * @param int                  $per_page Maximum rows per page.
	 * @return array{items:array<int,array<string,mixed>>,page:int,has_previous:bool,has_next:bool}
	 */
	public function customers( BusinessReportFilter $filter, int $page, int $per_page ): array;

	/**
	 * Return one cursor-bounded page of unified promotion activity.
	 *
	 * @param BusinessReportFilter                                     $filter Validated report filters.
	 * @param array{event_at:string,source_rank:int,event_id:int}|null $cursor Exclusive event cursor.
	 * @param int                                                      $limit  Maximum result count.
	 * @return array{items:array<int,array<string,mixed>>,has_more:bool,cursor:array<string,int|string>|null}
	 */
	public function activity( BusinessReportFilter $filter, ?array $cursor, int $limit ): array;

	/**
	 * Return report-ledger coverage facts.
	 *
	 * @return array<string,int|string|null>
	 */
	public function health(): array;
}
