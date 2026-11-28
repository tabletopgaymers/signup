{{--
Include this shared native dialog once in the shell. Call window.appRequestDecision to set the title, message, actions, and confirmation behavior for a particular operation.

## Slots

No caller slots.

--}}<dialog id="app-confirmation-dialog" class="app-user-disable-dialog" aria-labelledby="app-confirmation-title" aria-describedby="app-confirmation-message" data-confirmation-dialog data-notice-dismissible="false">
    <h2 id="app-confirmation-title" data-confirmation-title>Confirm action</h2>
    <p id="app-confirmation-message" data-confirmation-message></p>
    <div class="actions">
        <x-tg-ui::app.action type="button" data-confirmation-cancel autofocus>Cancel</x-tg-ui::app.action>
        <x-tg-ui::app.action type="button" data-confirmation-continue>Continue</x-tg-ui::app.action>
    </div>
</dialog>
