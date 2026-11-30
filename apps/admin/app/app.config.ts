export default defineAppConfig({
  ui: {
    colors: {
      primary: 'sky',
      secondary: 'cyan',
      neutral: 'slate'
    },
    input: {
      slots: { base: 'placeholder:text-muted' },
      variants: { variant: { outline: 'ring-(--ui-text-muted)' } }
    }
  }
})
