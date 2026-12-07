<?php
namespace App\Services;
use App\Models\{EmployeeSalaryPayment, FeePayment, FinancialAdjustment, SchoolExpense};
use App\Support\Money;
use Carbon\Carbon;
class SchoolCashReport {
 public function netInvoiceReceiptsForMonth(Carbon $month, string $currency): int
 {
  $start = $month->copy()->startOfMonth();
  $nextMonth = $start->copy()->addMonth();
  $receipts = (int) FeePayment::where('currency', $currency)->whereHas('fee')
   ->where('paid_on', '>=', $start->toDateString())->where('paid_on', '<', $nextMonth->toDateString())
   ->selectRaw('SUM(ROUND(amount * 100)) AS cents')->value('cents');
  $refunds = (int) FinancialAdjustment::join('fees', 'fees.id', '=', 'financial_adjustments.fee_id')
   ->where('fees.currency', $currency)->whereNull('fees.deleted_at')->where('kind', 'refund')
   ->where('financial_adjustments.created_at', '>=', $start)->where('financial_adjustments.created_at', '<', $nextMonth)
   ->selectRaw('SUM(ROUND(financial_adjustments.amount * 100)) AS cents')->value('cents');

  return $receipts - $refunds;
 }

 public function currencyTotals(Carbon $month, string $currency): array
 {
  $start = $month->copy()->startOfMonth();
  $end = $start->copy()->endOfMonth();
  $dates = [$start->toDateString(), $end->toDateString()];
  $receipts = (int) FeePayment::where('currency', $currency)->whereBetween('paid_on', $dates)
   ->selectRaw('SUM(ROUND(amount * 100)) AS cents')->value('cents');
  $refunds = (int) FinancialAdjustment::join('fees', 'fees.id', '=', 'financial_adjustments.fee_id')
   ->where('fees.currency', $currency)->where('kind', 'refund')->whereBetween('financial_adjustments.created_at', [$start, $end])
   ->selectRaw('SUM(ROUND(financial_adjustments.amount * 100)) AS cents')->value('cents');
  $expenses = (int) SchoolExpense::where('currency', $currency)->whereBetween('spent_on', $dates)
   ->selectRaw('SUM(ROUND(amount * 100)) AS cents')->value('cents');
  $remaining = $receipts - $refunds - $expenses;

  return compact('receipts', 'refunds', 'expenses', 'remaining');
 }

 public function salaryPaidForMonth(Carbon $month): array
 {
  $payments = EmployeeSalaryPayment::whereDate('paid_on', '>=', $month->copy()->startOfMonth())
   ->whereDate('paid_on', '<=', $month->copy()->endOfMonth())
   ->get(['total_cents', 'weekend_cents', 'deduction_details']);

  $earlySalary = (int) SchoolExpense::where('currency', 'USD')->whereNotNull('employee_id')
   ->whereNotNull('recover_from_month')
   ->whereDate('spent_on', '>=', $month->copy()->startOfMonth())
   ->whereDate('spent_on', '<=', $month->copy()->endOfMonth())
   ->selectRaw('SUM(ROUND(amount * 100)) AS cents')->value('cents');

  return [
   'total' => $payments->sum('total_cents'),
   'early' => $earlySalary,
   'weekend' => $payments->sum(fn (EmployeeSalaryPayment $payment) => EmployeeSalaryDeductions::weekendNet(
    $payment->weekend_cents, $payment->total_cents, collect($payment->deduction_details),
   ) ?? 0),
  ];
 }

 public function availableBalance(string $currency): int
 {
  $through = today();
  $receipts = (int) FeePayment::where('currency', $currency)->whereDate('paid_on', '<=', $through->toDateString())
   ->selectRaw('SUM(ROUND(amount * 100)) AS cents')->value('cents');
  $refunds = (int) FinancialAdjustment::join('fees', 'fees.id', '=', 'financial_adjustments.fee_id')
   ->where('fees.currency', $currency)->where('kind', 'refund')->where('financial_adjustments.created_at', '<', $through->copy()->startOfDay()->addDay())
   ->selectRaw('SUM(ROUND(financial_adjustments.amount * 100)) AS cents')->value('cents');
  $expenses = (int) SchoolExpense::where('currency', $currency)->whereDate('spent_on', '<=', $through->toDateString())
   ->selectRaw('SUM(ROUND(amount * 100)) AS cents')->value('cents');
  $payroll = $currency === 'USD'
   ? (int) EmployeeSalaryPayment::whereDate('paid_on', '<=', $through->toDateString())->sum('total_cents')
   : 0;

  return $receipts - $refunds - $expenses - $payroll;
 }

 public function month(string $date): array {
  $start=Carbon::parse($date)->startOfMonth(); $end=$start->copy()->endOfMonth(); $days=[]; $totals=[];
  foreach (range(1, $start->daysInMonth) as $day) $days[$start->copy()->day($day)->toDateString()]=[];
  $add=function($date,$currency,$kind,$amount) use (&$days,&$totals) {
   $empty=['receipts'=>0,'refunds'=>0,'expenses'=>0];
   $days[$date][$currency] ??= $empty; $totals[$currency] ??= $empty;
   $days[$date][$currency][$kind]+=$amount; $totals[$currency][$kind]+=$amount;
  };
  foreach(FeePayment::whereBetween('paid_on',[$start->toDateString(),$end->toDateString()])->get() as $p) $add($p->paid_on->toDateString(),$p->currency,'receipts',Money::cents($p->amount));
  foreach(FinancialAdjustment::join('fees','fees.id','=','financial_adjustments.fee_id')->where('kind','refund')->whereBetween('financial_adjustments.created_at',[$start,$end])->select('financial_adjustments.*','fees.currency')->get() as $p) $add($p->created_at->toDateString(),$p->currency,'refunds',Money::cents($p->amount));
  foreach(SchoolExpense::whereBetween('spent_on',[$start->toDateString(),$end->toDateString()])->get() as $p) $add($p->spent_on->toDateString(),$p->currency,'expenses',Money::cents($p->amount));
  foreach($totals as &$total) $total['remaining']=$total['receipts']-$total['refunds']-$total['expenses'];
  return ['days'=>$days,'totals'=>$totals,'month'=>$start];
 }
}
