Cursor
======

The Cursor bridge gives access to the models of a `Cursor`_ account, either through the `Cloud Agents API`_ or
through the local `Cursor CLI`_. Both take a text prompt and answer with text: tool calling, structured output and
other content types are not supported.

Installation
------------

.. code-block:: terminal

    $ composer require symfony/ai-cursor-platform

Cloud Agents API
----------------

With only an API key, each prompt runs as a Cloud Agent without repository::

    use Symfony\AI\Platform\Bridge\Cursor\Factory;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    $platform = Factory::createPlatform($_ENV['CURSOR_API_KEY']);

    $result = $platform->invoke('auto', new MessageBag(Message::ofUser('What is Symfony?')));

    echo $result->asText();

.. caution::

    The tools of the agent run on Cursor's machines. Do not send input you do not trust if your agents have access
    to secrets or MCP servers. The Cloud Agents API is in public beta.

Command Line Interface
----------------------

Without API key, the bridge runs the ``cursor-agent`` binary installed on the machine::

    $platform = Factory::createPlatform();

By default, the CLI runs in an empty sandbox whose permission rules deny reading, writing, shell commands, web
fetching and MCP tools. These are rules of the CLI, not an operating system sandbox. To use the CLI with an API key,
pass it as ``CURSOR_API_KEY`` in the ``environment`` argument.

.. caution::

    Setting a ``workspace`` removes this protection: the CLI then has the permissions configured in that directory.
    Its ``ask`` mode alone still runs shell commands and reads files outside of the workspace, so never combine a
    ``workspace`` with input you do not trust.

Models
------

The available models depend on the Cursor account, so the catalog accepts any model name. ``auto`` lets Cursor
choose the model.

Options
-------

``stream``
    Receives the answer, and the thinking of the model, as it is generated.

``session_id``
    Continues a previous conversation, identified by the ``session_id`` metadata of its result.

``mode``
    ``agent`` or ``plan`` with the API, ``ask`` (the default) or ``plan`` with the CLI.

``wait_for_result``
    With the API and ``stream``, the run goes on for a few seconds after the last word of the agent. Set this option to
    ``false`` to end the stream when the agent ends its turn instead, so that the answer is complete sooner. The
    token usage of the run is not reported then.

Symfony Integration
-------------------

With the :doc:`AI Bundle </bundles/ai-bundle>`, configure the platform as follows:

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        platform:
            cursor:
                api_key: '%env(CURSOR_API_KEY)%'

Leave out ``api_key`` to use the CLI. The ``binary``, ``workspace``, ``timeout`` and ``environment`` options
configure it.

.. _`Cursor`: https://cursor.com/
.. _`Cloud Agents API`: https://cursor.com/docs/cloud-agent/api/endpoints
.. _`Cursor CLI`: https://cursor.com/docs/cli/headless
