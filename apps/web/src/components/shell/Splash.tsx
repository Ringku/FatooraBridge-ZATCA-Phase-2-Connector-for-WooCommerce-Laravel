import { Spinner } from '../ui/Spinner'
import { Mark } from './Wordmark'

export function Splash() {
  return (
    <div className="grid min-h-screen place-items-center" aria-busy="true">
      <div className="flex flex-col items-center gap-4 text-ink-3">
        <Mark className="size-10" />
        <Spinner className="size-4" />
      </div>
    </div>
  )
}
