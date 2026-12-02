export default defineAppConfig({
  ui: {
    colors: {
      primary: 'sky',
      secondary: 'cyan',
      neutral: 'slate'
    },
    formField: {
      slots: { labelWrapper: 'flex-col items-start gap-0.5', hint: 'text-xs leading-normal' }
    },
    input: {
      slots: { base: 'placeholder:text-muted' },
      variants: { variant: { outline: 'ring-(--ui-text-muted)' } }
    }
  }
})
