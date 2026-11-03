import { DirectionProvider as RadixDirection } from '@radix-ui/react-direction'
import type { ReactNode } from 'react'
import { useLocale } from '../../i18n'

/** Radix menus and dialogs follow the reading direction of the current language. */
export function DirectionProvider({ children }: { children: ReactNode }) {
  const { dir } = useLocale()
  return <RadixDirection dir={dir}>{children}</RadixDirection>
}
