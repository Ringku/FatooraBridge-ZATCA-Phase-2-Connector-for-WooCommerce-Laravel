import { clsx } from 'clsx'
import { forwardRef, useId, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes } from 'react'
import { CaretDownIcon } from '@phosphor-icons/react'

const control =
  'block w-full rounded-md border bg-surface text-ink placeholder:text-ink-4 transition-colors duration-100 ' +
  'focus:outline-none focus:ring-3 focus:ring-brand-500/15 disabled:bg-sunken disabled:text-ink-3 ' +
  'read-only:bg-sunken'

const tone = (invalid: boolean) => (invalid ? 'border-bad focus:border-bad focus:ring-bad/15' : 'border-line-strong hover:border-ink-4 focus:border-brand-600')

type FieldProps = {
  label: ReactNode
  hint?: ReactNode
  error?: string | string[] | null
  optional?: boolean
  optionalLabel?: string
  className?: string
  children: (props: { id: string; describedBy: string | undefined; invalid: boolean }) => ReactNode
}

/** Label, control, hint and error wired together for screen readers. */
export function Field({ label, hint, error, optional, optionalLabel, className, children }: FieldProps) {
  const id = useId()
  const message = Array.isArray(error) ? error[0] : error
  const hintId = hint ? `${id}-hint` : undefined
  const errorId = message ? `${id}-error` : undefined
  const describedBy = [errorId, hintId].filter(Boolean).join(' ') || undefined

  return (
    <div className={clsx('min-w-0', className)}>
      <label htmlFor={id} className="mb-1.5 flex items-baseline justify-between gap-2 text-[0.8125rem] font-medium text-ink">
        <span>{label}</span>
        {optional && <span className="text-2xs font-normal text-ink-3">{optionalLabel}</span>}
      </label>
      {children({ id, describedBy, invalid: Boolean(message) })}
      {message ? (
        <p id={errorId} className="mt-1.5 text-[0.8125rem] text-bad">
          {message}
        </p>
      ) : hint ? (
        <p id={hintId} className="mt-1.5 text-[0.8125rem] text-ink-3">
          {hint}
        </p>
      ) : null}
    </div>
  )
}

type InputProps = InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean; ltr?: boolean }

export const Input = forwardRef<HTMLInputElement, InputProps>(function Input({ invalid = false, ltr = false, className, ...rest }, ref) {
  return (
    <input
      ref={ref}
      dir={ltr ? 'ltr' : undefined}
      aria-invalid={invalid || undefined}
      className={clsx(control, tone(invalid), 'h-9 px-3 text-sm', ltr && 'text-start', className)}
      {...rest}
    />
  )
})

type SelectProps = SelectHTMLAttributes<HTMLSelectElement> & { invalid?: boolean }

export const Select = forwardRef<HTMLSelectElement, SelectProps>(function Select({ invalid = false, className, children, ...rest }, ref) {
  return (
    <div className="relative">
      <select ref={ref} aria-invalid={invalid || undefined} className={clsx(control, tone(invalid), 'h-9 appearance-none ps-3 pe-9 text-sm', className)} {...rest}>
        {children}
      </select>
      <CaretDownIcon aria-hidden className="pointer-events-none absolute inset-y-0 end-3 my-auto size-3.5 text-ink-3" weight="bold" />
    </div>
  )
})
