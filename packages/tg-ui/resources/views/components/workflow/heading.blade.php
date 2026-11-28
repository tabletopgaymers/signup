{{--
Use for a workflow section header with nearby actions. It uses the section heading-row variant and adds shared workflow spacing. The caller sets the semantic heading level.

## Slots

The default slot holds the heading and action markup.

--}}<x-tg-ui::app.heading-row variant="section" {{ $attributes->class(['workflow-heading']) }}>{{ $slot }}</x-tg-ui::app.heading-row>
