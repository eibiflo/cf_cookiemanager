

===========================
EventDispatcher (PSR-14 Events)
===========================


Register ClassifyContent Event Listener
------------------------------------------

1. Open your Services.yaml or Services.php file from your Extension.

2. Add the following code snippet to register the `ClassifyContent` event listener:

.. code-block:: php

    YourVendor\YourSitepackage\EventListner\ClassifyContent:
      tags:
        - name: event.listener


Handling the 'ClassifyContentEvent'
------------------------------

The `ClassifyContent` event listener handles the `ClassifyContentEvent` and performs custom logic.

1. Create a new PHP class in your TYPO3 extension, e.g., `EXT:your_sitepackage/Classes/EventListner/ClassifyContent.php`.

3. Implement the `__invoke` method in the class, which will handle the event. The method should accept a `ClassifyContentEvent` object as a parameter.

.. code-block:: php

    namespace YourVendor\YourSitepackage\EventListner;

    use CodingFreaks\CfCookiemanager\Event\ClassifyContentEvent;
    use TYPO3\CMS\Extbase\Utility\DebuggerUtility;

    class ClassifyContent
    {
        /**
         * Handle the ClassifyContentEvent, handle the provider URL and set the service identifier.
         *
         * @param ClassifyContentEvent $event The ClassifyContentEvent object
         */
        public function __invoke(ClassifyContentEvent $event): void
        {
            // Custom logic goes here

            // Example: Dump a debug message
            // DebuggerUtility::var_dump("SitePackage invoke");

            // Example: Access the provider URL
            // DebuggerUtility::var_dump($event->getProviderURL());

            // Example: Set the service identifier
            // $event->setServiceIdentifier("TESTServiceIdentifier");
        }
    }

.. Tip::
    Please note that you need to replace: YourVendor\YourSitepackage\ with the correct namespaces for your extension.


ClassifyFormEvent
-----------------

With :guilabel:`Content blocker` on, ``ClassifyFormEvent`` is dispatched for every form of a
page, after the built-in captcha detection. Skipped are forms inside a ``data-cf-block`` block
and forms with ``data-script-blocking-disabled="true"``. Name the service the whole form waits for with
``setServiceIdentifier()``, or pass ``null`` to leave the form as it is. The form is held back only if the banner knows the
service and the visitor can decline it.

.. code-block:: php

    namespace YourVendor\YourSitepackage\EventListener;

    use CodingFreaks\CfCookiemanager\Event\ClassifyFormEvent;

    final class ClassifyForm
    {
        public function __invoke(ClassifyFormEvent $event): void
        {
            // getFormHtml() is read only, getMarkers() lists the captcha markers found
            if (str_contains($event->getFormHtml(), 'my-captcha')) {
                $event->setServiceIdentifier('mycaptcha');
            }
        }
    }

Register it like the listener above (tag ``event.listener``).