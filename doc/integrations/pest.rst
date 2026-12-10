Pest
====

`Pest <https://pestphp.com>`_ is a testing framework for PHP built on top of
PHPUnit.

Pest binds the closures passed to ``test()``, ``it()``, ``beforeEach()`` and
``afterEach()`` to a test case instance. Phpactor can integrate with Pest to
infer the type of ``$this`` inside those closures, enabling completion,
goto-definition and diagnostics.

To do so you set :ref:`param_pest.enabled`:

.. code-block:: bash

   $ phpactor config:set pest.enabled true

The test case class is determined in the following order:

1. ``uses(TestCase::class)`` or ``pest()->extend(TestCase::class)`` in the
   test file itself.
2. ``uses(TestCase::class)->in('Feature')`` or
   ``pest()->extend(TestCase::class)->in('Feature')`` in the ``Pest.php``
   file. Phpactor looks for ``Pest.php`` in the directory of the test file and
   its parent directories (up to the directory containing ``composer.json``).
3. ``PHPUnit\Framework\TestCase`` otherwise.

Traits passed to ``uses()`` or ``pest()->use()`` are ignored.
