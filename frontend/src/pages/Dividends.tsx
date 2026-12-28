import { Fragment, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { api, errorMessage } from '../lib/api'
import { money, quantity, shortDate } from '../lib/format'
import { Banner, Card, EmptyState, ErrorBox, Spinner, StatTile } from '../components/ui'
import { SetupNeeded } from '../components/GettingStarted'
import { Explain } from '../components/Explain'
import { usePortfolioSelection } from '../lib/portfolioSelection'
import type { DividendEvent, DividendHolding, DividendReport, DividendStatus } from '../lib/types'

const VIEWS = [
  { value: 'income', label: 'My dividend income' },
  { value: 'stocks', label: 'By stock I hold' },
] as const

const STATUS: Record<DividendStatus, { label: string; className: string }> = {
  earned: { label: 'Earned', className: 'bg-green-100 text-green-800' },
  upcoming: { label: 'Book close ahead', className: 'bg-sky-100 text-sky-800' },
  announced: { label: 'No date yet', className: 'bg-slate-100 text-slate-700' },
  unconfirmed: { label: 'Check units', className: 'bg-amber-100 text-amber-900' },
  not_held: { label: 'Not held', className: 'bg-slate-50 text-slate-500' },
}

const HEAD = 'border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-500'

/** Dividend income by fiscal year, and the declared history of each holding. */
export function Dividends() {
  const [params, setParams] = useSearchParams()
  const view = params.get('view') === 'stocks' ? 'stocks' : 'income'
  const { activeId } = usePortfolioSelection()

  const report = useQuery({
    queryKey: ['dividends', activeId],
    queryFn: async () =>
      (await api.get<{ data: DividendReport }>(`/portfolios/${activeId}/dividends`)).data.data,
    enabled: activeId !== null,
  })

  if (activeId !== null && report.isLoading) return <Spinner label="Working out your dividends…" />
  if (report.isError) {
    return <ErrorBox message={errorMessage(report.error)} onRetry={() => report.refetch()} />
  }
  if (activeId === null || (report.data?.holdings.length === 0 && report.data.events.length === 0)) {
    return (
      <SetupNeeded
        title="No dividends to show"
        because="A dividend depends on how many shares you held before the book close, so this page needs your holdings."
      />
    )
  }
  if (report.data === undefined) return null

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">Dividends</h1>
          <p className="mt-1 text-sm text-slate-500">
            Counted in the fiscal year the <Explain term="book-close">book close</Explain> falls in, after{' '}
            {report.data.tax_percent}% tax.
          </p>
        </div>
        <div className="flex flex-wrap gap-2" role="group" aria-label="View">
          {VIEWS.map((option) => (
            <button
              key={option.value}
              type="button"
              aria-pressed={view === option.value}
              className={view === option.value ? 'btn-primary' : 'btn-secondary'}
              onClick={() => setParams(option.value === 'income' ? {} : { view: option.value }, { replace: true })}
            >
              {option.label}
            </button>
          ))}
        </div>
      </div>

      {view === 'income' ? (
        <Income report={report.data} portfolioId={activeId} />
      ) : (
        <ByStock report={report.data} />
      )}

      <p className="text-xs text-slate-500">
        Worked out from the declared percentage and the shares you held. No public source shows whether the money
        reached your bank, so check large amounts against your bank or MeroShare.
      </p>
    </div>
  )
}

function Income({ report, portfolioId }: { report: DividendReport; portfolioId: number }) {
  const [year, setYear] = useState(report.current_year.key)
  const current = report.years.find((y) => y.key === report.current_year.key)
  const previous = report.years.find((y) => y.key === report.previous_year.key)
  const selected = report.years.find((y) => y.key === year)
  const events = report.events.filter((event) => event.income_year === year)
  const unconfirmed = report.years.reduce((sum, y) => sum + y.unconfirmed_count, 0)

  return (
    <>
      <div className="grid gap-4 sm:grid-cols-3">
        <StatTile
          label={`This year (${report.current_year.label}) so far`}
          value={`Rs ${money(current?.net_cash)}`}
          hint={`${current?.earned_count ?? 0} dividends earned`}
          tone="gain"
        />
        <StatTile
          label="Still to come this year"
          value={`Rs ${money(current?.expected_net_cash)}`}
          hint={`${current?.expected_count ?? 0} declared, if you keep the shares`}
        />
        <StatTile
          label={`Last year (${report.previous_year.label})`}
          value={`Rs ${money(previous?.net_cash)}`}
          hint={
            previous !== undefined && previous.unconfirmed_count > 0
              ? `${previous.earned_count} earned, ${previous.unconfirmed_count} not counted yet`
              : `${previous?.earned_count ?? 0} dividends earned`
          }
        />
      </div>

      {unconfirmed > 0 && (
        <Banner tone="warning">
          <strong>
            {unconfirmed} past dividend{unconfirmed === 1 ? ' needs' : 's need'} your unit count.
          </strong>{' '}
          MeroShare only gives the date a holding last changed, so the app cannot tell how many shares you had
          before that. Rows marked &ldquo;Check units&rdquo; are left out of the totals until you enter the number.
        </Banner>
      )}

      <Card title="By fiscal year" subtitle="Select a year to see its dividends below.">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className={HEAD}>
                <th className="px-2 py-2">Fiscal year</th>
                <th className="px-2 py-2 text-right">Dividends</th>
                <th className="px-2 py-2 text-right">Cash before tax</th>
                <th className="px-2 py-2 text-right">Tax</th>
                <th className="px-2 py-2 text-right">You get</th>
                <th className="px-2 py-2 text-right">Bonus shares</th>
                <th className="px-2 py-2 text-right">Not counted</th>
              </tr>
            </thead>
            <tbody>
              {report.years.map((row) => (
                <tr key={row.key} className={clsx('border-b border-slate-100', row.key === year && 'bg-slate-50')}>
                  <td className="px-2 py-2">
                    <button
                      type="button"
                      aria-pressed={row.key === year}
                      className="font-medium text-slate-900 underline decoration-slate-300 underline-offset-2 hover:decoration-slate-900"
                      onClick={() => setYear(row.key)}
                    >
                      {row.label}
                    </button>
                  </td>
                  <td className="num px-2 py-2 text-right">{row.earned_count}</td>
                  <td className="num px-2 py-2 text-right">{money(row.gross_cash)}</td>
                  <td className="num px-2 py-2 text-right">{money(row.tax)}</td>
                  <td className="num px-2 py-2 text-right font-semibold">{money(row.net_cash)}</td>
                  <td className="num px-2 py-2 text-right">{quantity(row.bonus_units)}</td>
                  <td className="num px-2 py-2 text-right text-slate-500">
                    {row.unconfirmed_count === 0 ? '—' : `${row.unconfirmed_count} to check`}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      <Card title={`Dividends in ${selected?.label ?? year}`}>
        {events.length === 0 ? (
          <EmptyState title="No dividends in this year" hint="None of your shares had a book close in this year." />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className={HEAD}>
                  <th className="px-2 py-2">Stock</th>
                  <th className="px-2 py-2">Declared</th>
                  <th className="px-2 py-2">Book close</th>
                  <th className="px-2 py-2">Status</th>
                  <th className="px-2 py-2 text-right">Units</th>
                  <th className="px-2 py-2 text-right">Tax</th>
                  <th className="px-2 py-2 text-right">You get</th>
                  <th className="px-2 py-2 text-right">Bonus shares</th>
                </tr>
              </thead>
              <tbody>
                {events.map((event) => (
                  <EventRow key={event.id} event={event} portfolioId={portfolioId} />
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </>
  )
}

function EventRow({ event, portfolioId }: { event: DividendEvent; portfolioId: number }) {
  const open = event.status === 'unconfirmed'

  return (
    <tr className="border-b border-slate-100 align-top">
      <td className="px-2 py-2">
        <Link to={`/stocks/${event.symbol}`} className="font-medium text-slate-900 hover:underline">
          {event.symbol}
        </Link>
        <span className="block text-xs text-slate-500">for {event.fiscal_period}</span>
      </td>
      <td className="px-2 py-2 text-slate-700">{declared(event)}</td>
      <td className="whitespace-nowrap px-2 py-2 text-slate-700">
        {event.book_close_on === null ? 'Not set' : shortDate(event.book_close_on)}
      </td>
      <td className="px-2 py-2">
        <StatusTag status={event.status} />
      </td>
      <td className="px-2 py-2 text-right">
        <UnitsCell event={event} portfolioId={portfolioId} />
      </td>
      <td className="num px-2 py-2 text-right">{open ? '—' : money(event.tax)}</td>
      <td className="num px-2 py-2 text-right font-semibold">
        {open ? (
          <span className="text-xs font-normal text-slate-500">
            {money(event.possible_net_cash)} if {quantity(event.possible_units)} units
          </span>
        ) : (
          money(event.net_cash)
        )}
      </td>
      <td className="num px-2 py-2 text-right">{open ? '—' : quantity(event.bonus_units)}</td>
    </tr>
  )
}

/** Units held on the book close, correctable where the ledger cannot know. */
function UnitsCell({ event, portfolioId }: { event: DividendEvent; portfolioId: number }) {
  const client = useQueryClient()
  const [draft, setDraft] = useState<string | null>(null)

  const save = useMutation({
    mutationFn: async (units: number | null) => {
      const url = `/portfolios/${portfolioId}/dividends/${event.id}/units`
      const response =
        units === null
          ? await api.delete<{ data: DividendReport }>(url)
          : await api.put<{ data: DividendReport }>(url, { units })
      return response.data.data
    },
    onSuccess: (data) => {
      client.setQueryData(['dividends', portfolioId], data)
      setDraft(null)
    },
  })

  if (draft === null) {
    return (
      <div className="flex flex-col items-end gap-1">
        {event.status !== 'unconfirmed' && <span className="num">{quantity(event.units)}</span>}
        {event.can_set_units && (
          <button
            type="button"
            className="text-xs text-slate-600 underline hover:text-slate-900"
            aria-label={`Set units held for ${event.symbol} ${event.fiscal_period}`}
            onClick={() => setDraft(String(event.possible_units ?? event.units))}
          >
            {event.status === 'unconfirmed' ? 'Enter units' : event.units_set_by_hand ? 'Edited' : 'Edit'}
          </button>
        )}
      </div>
    )
  }

  const units = Number(draft)
  const valid = draft.trim() !== '' && Number.isFinite(units) && units >= 0

  return (
    <form
      className="flex flex-col items-end gap-1"
      onSubmit={(e) => {
        e.preventDefault()
        if (valid) save.mutate(units)
      }}
    >
      <input
        type="number"
        min="0"
        step="any"
        autoFocus
        className="input w-28 text-right"
        aria-label={`Units of ${event.symbol} held before ${shortDate(event.book_close_on)}`}
        value={draft}
        onChange={(e) => setDraft(e.target.value)}
      />
      <div className="flex gap-2 text-xs">
        <button type="submit" className="font-medium underline" disabled={!valid || save.isPending}>
          {save.isPending ? 'Saving…' : 'Save'}
        </button>
        {event.units_set_by_hand && (
          <button type="button" className="underline" disabled={save.isPending} onClick={() => save.mutate(null)}>
            Reset
          </button>
        )}
        <button type="button" className="underline" onClick={() => setDraft(null)}>
          Cancel
        </button>
      </div>
      {save.isError && <span className="text-xs text-red-700">{errorMessage(save.error)}</span>}
    </form>
  )
}

function ByStock({ report }: { report: DividendReport }) {
  const [open, setOpen] = useState<string | null>(null)

  return (
    <Card
      title="Every stock you hold"
      subtitle={`Last fiscal year (${report.previous_year.label}) beside this one (${report.current_year.label}), by book close. Select a stock for its full history.`}
    >
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead>
            <tr className={HEAD}>
              <th className="px-2 py-2">Stock</th>
              <th className="px-2 py-2 text-right">Units now</th>
              <th className="px-2 py-2">Last year, {report.previous_year.label}</th>
              <th className="px-2 py-2">This year, {report.current_year.label}</th>
            </tr>
          </thead>
          <tbody>
            {report.holdings.map((holding) => {
              const expanded = open === holding.symbol
              return (
                <Fragment key={holding.symbol}>
                  <tr className="border-b border-slate-100 align-top">
                    <td className="px-2 py-2">
                      <button
                        type="button"
                        aria-expanded={expanded}
                        className="text-left font-medium text-slate-900 hover:underline"
                        onClick={() => setOpen(expanded ? null : holding.symbol)}
                      >
                        <span aria-hidden className="mr-1 inline-block w-3 text-slate-400">
                          {expanded ? '−' : '+'}
                        </span>
                        {holding.symbol}
                      </button>
                      <span className="block pl-4 text-xs text-slate-500">{holding.name}</span>
                    </td>
                    <td className="num px-2 py-2 text-right">{quantity(holding.units)}</td>
                    <YearCell holding={holding} year={report.previous_year.key} />
                    <YearCell holding={holding} year={report.current_year.key} />
                  </tr>
                  {expanded && (
                    <tr className="border-b border-slate-200 bg-slate-50">
                      <td colSpan={4} className="px-4 py-3">
                        <History holding={holding} />
                      </td>
                    </tr>
                  )}
                </Fragment>
              )
            })}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

function YearCell({ holding, year }: { holding: DividendHolding; year: string }) {
  const rows = holding.history.filter((event) => event.income_year === year)

  if (rows.length === 0) {
    return (
      <td className="px-2 py-2 text-slate-500">{holding.checked_at === null ? 'No data' : 'None declared'}</td>
    )
  }

  return (
    <td className="px-2 py-2">
      {rows.map((event) => (
        <div key={event.id} className="space-y-0.5 pb-1">
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-slate-900">{declared(event)}</span>
            <StatusTag status={event.status} />
          </div>
          <div className="text-xs text-slate-500">{outcome(event)}</div>
        </div>
      ))}
    </td>
  )
}

function History({ holding }: { holding: DividendHolding }) {
  if (holding.history.length === 0) {
    return (
      <p className="text-sm text-slate-600">
        {holding.checked_at === null
          ? 'ShareSansar has no dividend page for this one, or it has not been checked yet.'
          : `No dividend declared, as of ${shortDate(holding.checked_at)}.`}
      </p>
    )
  }

  return (
    <table className="w-full text-sm">
      <thead>
        <tr className={HEAD}>
          <th className="px-2 py-1">Company year</th>
          <th className="px-2 py-1 text-right">Cash</th>
          <th className="px-2 py-1 text-right">Bonus</th>
          <th className="px-2 py-1">Book close</th>
          <th className="px-2 py-1">For you</th>
        </tr>
      </thead>
      <tbody>
        {holding.history.map((event) => (
          <tr key={event.id} className="border-b border-slate-100">
            <td className="px-2 py-1">{event.fiscal_period}</td>
            <td className="num px-2 py-1 text-right">{trimPercent(event.cash_percent)}</td>
            <td className="num px-2 py-1 text-right">{trimPercent(event.bonus_percent)}</td>
            <td className="px-2 py-1">{event.book_close_on === null ? 'Not set' : shortDate(event.book_close_on)}</td>
            <td className="px-2 py-1 text-slate-600">{outcome(event)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

function StatusTag({ status }: { status: DividendStatus }) {
  return (
    <span className={clsx('whitespace-nowrap rounded px-1.5 py-0.5 text-xs font-medium', STATUS[status].className)}>
      {STATUS[status].label}
    </span>
  )
}

function trimPercent(value: number | null): string {
  return value === null || value === 0 ? '—' : `${Number(value.toFixed(2))}%`
}

function declared(event: DividendEvent): string {
  const parts = [
    event.cash_percent ? `${trimPercent(event.cash_percent)} cash` : null,
    event.bonus_percent ? `${trimPercent(event.bonus_percent)} bonus` : null,
  ].filter((part) => part !== null)

  return parts.length === 0 ? 'Nothing declared' : parts.join(' + ')
}

/** What the dividend came to for this portfolio, in one line. */
function outcome(event: DividendEvent): string {
  if (event.status === 'not_held') return 'You did not hold it'
  if (event.status === 'unconfirmed') return 'Enter your units on the income view'

  const parts = [
    event.net_cash > 0 ? `Rs ${money(event.net_cash)}` : null,
    event.bonus_units > 0 ? `${quantity(event.bonus_units)} bonus shares` : null,
  ].filter((part) => part !== null)

  return `${parts.length === 0 ? 'Nothing after tax' : parts.join(' + ')} on ${quantity(event.units)} units`
}
