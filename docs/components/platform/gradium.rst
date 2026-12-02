Gradium
=======

Gradium offers low-latency text-to-speech (TTS) and speech-to-text (STT) models. The Symfony AI
Platform component bridges the Gradium REST endpoints (``/api/speech/tts``, ``/api/speech/asr``).

For comprehensive information about Gradium, see the `Gradium API reference`_.

Installation
------------

To use Gradium with Symfony AI Platform, install the bridge:

.. code-block:: terminal

    $ composer require symfony/ai-gradium-platform

Setup
-----

Authentication
~~~~~~~~~~~~~~

Gradium requires an API key, which you can create from `Gradium Studio`_. Configure it in your
environment file:

.. code-block:: bash

    GRADIUM_API_KEY=your-gradium-api-key

The key is sent in the ``x-api-key`` header on every request.

Alternatively, you can omit the API key and pass an HTTP client that is already configured with a
base URI and the ``x-api-key`` header. In that case the ``endpoint`` argument is ignored, as the
pre-configured client is used as-is.

Data Residency
~~~~~~~~~~~~~~

Requests go to ``https://api.gradium.ai/api/`` by default and are routed to the nearest cluster.
Organizations enrolled in `data residency`_ can pin the processing to a region with the
``endpoint`` argument::

    use Symfony\AI\Platform\Bridge\Gradium\Factory;

    $platform = Factory::createPlatform('https://eu.api.gradium.ai/api/', $_ENV['GRADIUM_API_KEY']);

Usage
-----

Gradium serves both text-to-speech and speech-to-text under the ``default`` model, which always
selects its latest production model. The bridge picks the endpoint from the input: a
:class:`Symfony\\AI\\Platform\\Message\\Content\\Text` or a string is synthesized, an
:class:`Symfony\\AI\\Platform\\Message\\Content\\Audio` is transcribed.

Text-to-speech
~~~~~~~~~~~~~~

Pass the text and a voice from the `Gradium voice library`_ (or one of your custom voices) through
the ``voice`` option::

    use Symfony\AI\Platform\Bridge\Gradium\Factory;
    use Symfony\AI\Platform\Message\Content\Text;

    $platform = Factory::createPlatform(apiKey: $_ENV['GRADIUM_API_KEY']);

    $result = $platform->invoke('default', new Text('Hello world'), [
        'voice' => 'Bla6SbVMczYnOhfK', // Marlowe
    ]);

    file_put_contents('/tmp/out.wav', $result->asBinary());

The audio is returned as WAV (48 kHz, 16-bit, mono) unless you set the ``output_format`` option to
``opus``, ``pcm``, ``pcm_8000``, ``pcm_16000``, ``pcm_22050``, ``pcm_24000``, ``pcm_44100``,
``pcm_48000``, ``ulaw_8000`` or ``alaw_8000``. The `voice settings`_ (``temp``, ``padding_bonus``,
``rewrite_rules``…) go into the ``json_config`` option, and a pronunciation dictionary into the
``pronunciation_id`` option::

    $platform->invoke('default', new Text('Hello world'), [
        'voice' => 'Bla6SbVMczYnOhfK',
        'output_format' => 'opus',
        'json_config' => ['padding_bonus' => -1.0, 'rewrite_rules' => 'en'],
    ]);

Streaming text-to-speech
........................

Pass the ``stream`` option to consume the audio progressively while Gradium generates it::

    use Symfony\AI\Platform\Result\Stream\Delta\BinaryDelta;

    $result = $platform->invoke('default', new Text('Hello world'), [
        'voice' => 'Bla6SbVMczYnOhfK',
        'stream' => true,
    ]);

    foreach ($result->asStream() as $chunk) {
        if ($chunk instanceof BinaryDelta) {
            echo $chunk->getData();
        }
    }

Speech-to-text
~~~~~~~~~~~~~~

Pass an :class:`Symfony\\AI\\Platform\\Message\\Content\\Audio` instance. Gradium accepts WAV, raw
PCM (24 kHz, 16-bit, mono) and Ogg Opus audio. The bridge uploads the audio as raw bytes with its
``Content-Type`` header, and files are streamed from disk, so even large recordings do not have to
fit in memory::

    use Symfony\AI\Platform\Bridge\Gradium\Factory;
    use Symfony\AI\Platform\Message\Content\Audio;

    $platform = Factory::createPlatform(apiKey: $_ENV['GRADIUM_API_KEY']);

    $result = $platform->invoke('default', Audio::fromFile('/path/to/audio.wav'));
    echo $result->asText().PHP_EOL;

The language is detected from the audio unless you set it, along with the other
`transcription settings`_ (``delay_in_frames``, ``temp``, ``padding_bonus``…), in the
``json_config`` option::

    $platform->invoke('default', Audio::fromFile('/path/to/audio.wav'), [
        'json_config' => ['language' => 'fr', 'delay_in_frames' => 16],
    ]);

Streaming speech-to-text
........................

Gradium returns the transcript as segments while it processes the audio. Pass the ``stream``
option to consume them as they arrive::

    $result = $platform->invoke('default', Audio::fromFile('/path/to/audio.wav'), ['stream' => true]);

    foreach ($result->asStream() as $delta) {
        echo $delta;
    }

Error Handling
--------------

Gradium answers authentication failures and rejected requests with an HTTP 500 and a plain-text
message, e.g. ``error from server 1008: API key is revoked or expired``. The bridge throws a
:class:`Symfony\\AI\\Platform\\Exception\\ServerException` carrying that message. Errors raised
while a transcript is streamed are thrown as a
:class:`Symfony\\AI\\Platform\\Exception\\RuntimeException`.

Bundle Configuration
--------------------

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        platform:
            gradium:
                api_key: '%env(GRADIUM_API_KEY)%'
                # endpoint: 'https://eu.api.gradium.ai/api/'

Examples
--------

See the ``examples/gradium/`` directory for complete working examples:

* ``text-to-speech.php`` - TTS, audio piped to stdout
* ``text-to-speech-as-stream.php`` - streamed TTS, audio chunks piped to stdout
* ``speech-to-text.php`` - STT, transcript written to stdout

.. _Gradium API reference: https://docs.gradium.ai/api-reference/introduction
.. _Gradium Studio: https://studio.gradium.ai/
.. _data residency: https://docs.gradium.ai/guides/data-residency
.. _Gradium voice library: https://docs.gradium.ai/guides/voices/flagship-voices
.. _voice settings: https://docs.gradium.ai/guides/voice-settings
.. _transcription settings: https://docs.gradium.ai/guides/transcription-settings
