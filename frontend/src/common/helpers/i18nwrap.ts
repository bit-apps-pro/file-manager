import { getServerVariable } from '@config/serverVariables'

// eslint-disable-next-line no-underscore-dangle, @typescript-eslint/naming-convention
const __ = (text: string) => {
  const translations = getServerVariable('translations', {})
  if (text in translations) {
    return translations[text]
  }
  return text
}

const PLACEHOLDER = /%(?:(\d+)\$)?[ds]/g

/** Fills "%s" placeholders in order and "%1$s" placeholders by number; one without a value stays as it is. */
const sprintf = (text: string, ...vars: string[]) => {
  const inOrder = [...vars]

  return text.replace(
    PLACEHOLDER,
    (placeholder, position?: string) =>
      (position ? vars[Number(position) - 1] : inOrder.shift()) ?? placeholder
  )
}

export { __, sprintf }
