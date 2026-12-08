"""The LLM clients of gen_aliases.py (used by enrich.py and gen_intents.py too) over a
mocked urllib layer: request shape, reply parsing, 429 / 529 retries, provider choice."""

from __future__ import annotations

import email.message
import io
import json
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

import pytest

import enrich
import gen_aliases as ga

REPO_ROOT = Path(__file__).resolve().parents[2]
INPUT_SQL = REPO_ROOT / "fixtures" / "products.input.sql"


class _Response(io.BytesIO):
    def __enter__(self) -> _Response:
        return self

    def __exit__(self, *exc: object) -> None:
        self.close()


def _http_error(code: int, retry_after: str | None = None,
                body: str = "{}") -> urllib.error.HTTPError:
    headers = email.message.Message()
    if retry_after is not None:
        headers["retry-after"] = retry_after
    return urllib.error.HTTPError(ga.ANTHROPIC_URL, code, "error", headers,
                                  io.BytesIO(body.encode("utf-8")))


def _api_error(code: int, kind: str, message: str) -> urllib.error.HTTPError:
    return _http_error(code, body=json.dumps(
        {"type": "error", "error": {"type": kind, "message": message}}))


class FakeHttp:
    """Stands in for urllib.request.urlopen: records each request, plays back replies."""

    def __init__(self, replies: list[Any]) -> None:
        self.replies = list(replies)
        self.requests: list[urllib.request.Request] = []
        self.timeouts: list[float] = []

    def __call__(self, request: urllib.request.Request, timeout: float = 0) -> _Response:
        self.requests.append(request)
        self.timeouts.append(timeout)
        reply = self.replies.pop(0)
        if isinstance(reply, Exception):
            raise reply
        return _Response(json.dumps(reply).encode("utf-8"))

    def body(self, index: int = 0) -> dict[str, Any]:
        data = self.requests[index].data
        assert isinstance(data, bytes)
        return json.loads(data.decode("utf-8"))

    def header(self, name: str, index: int = 0) -> str | None:
        # urllib stores header names capitalized ("X-api-key").
        return self.requests[index].get_header(name.capitalize())


def _message(*blocks: dict[str, Any], stop: str = "end_turn",
             usage: tuple[int, int] = (0, 0)) -> dict[str, Any]:
    return {"type": "message", "role": "assistant", "content": list(blocks), "stop_reason": stop,
            "usage": {"input_tokens": usage[0], "output_tokens": usage[1]}}


@pytest.fixture
def http(monkeypatch: pytest.MonkeyPatch):
    def install(replies: list[Any]) -> FakeHttp:
        fake = FakeHttp(replies)
        monkeypatch.setattr(urllib.request, "urlopen", fake)
        return fake

    return install


def test_anthropic_request_shape(http) -> None:
    fake = http([_message({"type": "text", "text": "{\"a\": 1}"})])
    client = ga.anthropic_client("claude-opus-5-5", "sk-test", max_tokens=1234, timeout=30)

    assert client("SYSTEM", "USER") == "{\"a\": 1}"
    request = fake.requests[0]
    assert request.full_url == "https://api.anthropic.com/v1/messages"
    assert request.get_method() == "POST"
    assert fake.header("x-api-key") == "sk-test"
    assert fake.header("anthropic-version") == "2023-06-01"
    assert fake.header("content-type") == "application/json"
    assert fake.header("authorization") is None
    assert fake.body() == {
        "model": "claude-opus-5-5",
        "max_tokens": 1234,
        "system": "SYSTEM",
        "messages": [{"role": "user", "content": "USER"}],
        "output_config": {"effort": "low"},
    }  # no temperature, top_p or thinking
    assert fake.timeouts == [30]


@pytest.mark.parametrize("effort", ["medium", "high", "xhigh", "max"])
def test_anthropic_sends_the_effort_and_never_thinking(http, effort: str) -> None:
    fake = http([_message({"type": "text", "text": "x"})])
    ga.anthropic_client("m", "k", effort=effort)("s", "u")
    assert fake.body()["output_config"] == {"effort": effort}
    assert "thinking" not in fake.body()


def test_an_empty_effort_sends_no_output_config(http) -> None:
    fake = http([_message({"type": "text", "text": "x"})])
    ga.anthropic_client("m", "k", effort="")("s", "u")
    assert "output_config" not in fake.body()
    assert "thinking" not in fake.body()


def test_anthropic_returns_the_first_text_block(http) -> None:
    http([_message(
        {"type": "thinking", "thinking": "", "signature": "x"},
        {"type": "text", "text": "first"},
        {"type": "text", "text": "second"},
    )])
    assert ga.anthropic_client("m", "k")("s", "u") == "first"


@pytest.mark.parametrize("stop", ["refusal", "max_tokens"])
def test_anthropic_without_a_text_block_raises_value_error(http, stop: str) -> None:
    http([_message({"type": "thinking", "thinking": ""}, stop=stop)])
    with pytest.raises(ValueError, match=stop):
        ga.anthropic_client("m", "k")("s", "u")


def test_anthropic_retries_429_and_529_honouring_retry_after(http) -> None:
    fake = http([
        _http_error(429, "7"),
        _http_error(529),
        _http_error(429, "Wed, 21 Oct 2026 07:28:00 GMT"),
        _message({"type": "text", "text": "ok"}),
    ])
    waits: list[float] = []
    client = ga.anthropic_client("m", "k", retries=4, sleep=waits.append)

    assert client("s", "u") == "ok"
    assert waits == [7.0, 4.0, 8.0]  # retry-after, then the 2, 4, 8 s backoff
    assert len(fake.requests) == 4
    assert all(fake.body(i) == fake.body(0) for i in range(4))


def test_anthropic_retry_after_is_capped(http) -> None:
    http([_http_error(529, "100000"), _message({"type": "text", "text": "ok"})])
    waits: list[float] = []
    assert ga.anthropic_client("m", "k", sleep=waits.append)("s", "u") == "ok"
    assert waits == [120.0]


def test_anthropic_gives_up_after_the_last_retry(http) -> None:
    fake = http([_http_error(529), _http_error(529), _http_error(529)])
    waits: list[float] = []
    with pytest.raises(urllib.error.HTTPError) as error:
        ga.anthropic_client("m", "k", retries=2, sleep=waits.append)("s", "u")
    assert error.value.code == 529
    assert len(fake.requests) == 3
    assert waits == [2.0, 4.0]


@pytest.mark.parametrize(("code", "hint"), [
    (400, "ALIAS_LLM_MODEL"), (401, "ALIAS_LLM_API_KEY"), (403, "may not use"),
    (404, "ALIAS_LLM_MODEL"),
])
def test_anthropic_client_errors_are_fatal_and_never_retried(http, code: int, hint: str) -> None:
    fake = http([_api_error(code, "some_error", "the server's own message")])
    waits: list[float] = []
    with pytest.raises(ga.FatalLLMError) as error:
        ga.anthropic_client("m", "sk-secret", sleep=waits.append)("s", "u")
    message = str(error.value)
    assert f"HTTP {code}" in message and "the server's own message" in message and hint in message
    assert "sk-secret" not in message
    assert len(fake.requests) == 1 and waits == []


@pytest.mark.parametrize(("code", "text"), [
    (400, "Your credit balance is too low to access the Anthropic API."),
    (429, "You have reached your specified workspace spend limit."),
    (402, "Billing problem on this account."),
    (529, "Spending_limit reached"),
])
def test_credit_billing_or_spend_limit_is_fatal_whatever_the_status(
    http, code: int, text: str
) -> None:
    fake = http([_api_error(code, "invalid_request_error", text)])
    with pytest.raises(ga.FatalLLMError, match="credit, billing or spend limit"):
        ga.anthropic_client("m", "k", sleep=lambda s: None)("s", "u")
    assert len(fake.requests) == 1


def test_a_plain_text_error_body_is_read_too(http) -> None:
    http([_http_error(401, body="<html>Unauthorized</html>")])
    with pytest.raises(ga.FatalLLMError, match="Unauthorized"):
        ga.anthropic_client("m", "k")("s", "u")


def test_network_errors_are_not_fatal(http) -> None:
    http([urllib.error.URLError("connection reset")])
    with pytest.raises(urllib.error.URLError) as error:
        ga.anthropic_client("m", "k")("s", "u")
    assert not isinstance(error.value, ga.FatalLLMError)


def test_the_openai_client_stops_on_the_same_errors(http) -> None:
    http([_http_error(401, body='{"error": {"message": "Incorrect API key"}}')])
    with pytest.raises(ga.FatalLLMError, match="Incorrect API key"):
        ga.openai_client("https://llm.example/v1", "m", "k")("s", "u")
    http([_http_error(500)])
    with pytest.raises(urllib.error.HTTPError):
        ga.openai_client("https://llm.example/v1", "m", "k")("s", "u")


def test_usage_adds_up_over_replies_and_prices_the_estimate(http) -> None:
    http([_message({"type": "text", "text": "a"}, usage=(1200, 300)),
          _message({"type": "thinking", "thinking": ""}, stop="max_tokens", usage=(800, 2048)),
          _message({"type": "text", "text": "b"}, usage=(1000, 200))])
    client = ga.anthropic_client("m", "k")
    client("s", "u")
    with pytest.raises(ValueError):
        client("s", "u")  # a reply without text is still paid for
    client("s", "u")
    assert client.usage == {"input_tokens": 3000, "output_tokens": 2548, "requests": 3}
    assert ga.usage_line(client, None, None) == "tokens in 3,000 / out 2,548"
    # Sonnet 5.5: $2 / $10 per million: 3000 * 2 + 2548 * 10 = 31,480 / 1e6.
    assert ga.usage_line(client, 2.0, 10.0) == "tokens in 3,000 / out 2,548, est. $0.0315"
    assert ga.usage_line(client, 2.0, None) == "tokens in 3,000 / out 2,548"
    assert ga.usage_line(ga.openai_client("https://x", "m", "k"), 2.0, 10.0) == ""


@pytest.mark.parametrize("code", [500])
def test_anthropic_does_not_retry_other_errors(http, code: int) -> None:
    fake = http([_http_error(code)])
    waits: list[float] = []
    with pytest.raises(urllib.error.HTTPError):
        ga.anthropic_client("m", "k", sleep=waits.append)("s", "u")
    assert len(fake.requests) == 1
    assert waits == []


def test_openai_client_is_unchanged(http) -> None:
    fake = http([{"choices": [{"message": {"content": "hi"}}]}])
    client = ga.openai_client("https://llm.example/v1/", "gpt-x", "key")

    assert client("S", "U") == "hi"
    assert fake.requests[0].full_url == "https://llm.example/v1/chat/completions"
    assert fake.header("authorization") == "Bearer key"
    assert fake.body() == {"model": "gpt-x", "temperature": 0, "messages": [
        {"role": "system", "content": "S"}, {"role": "user", "content": "U"}]}


def _settings(**overrides: Any) -> dict[str, Any]:
    return {"provider": "openai", "base_url": "", "model": "", "api_key": "",
            "max_tokens": 2048, "effort": "low"} | overrides


def test_client_from_settings_picks_the_provider(http) -> None:
    fake = http([_message({"type": "text", "text": "a"}),
                 {"choices": [{"message": {"content": "o"}}]}])
    anthropic = ga.client_from_settings(_settings(
        provider=" Anthropic ", base_url="https://ignored.example/v1", model="claude-sonnet-5-5",
        api_key="k", max_tokens=99))
    assert anthropic("s", "u") == "a"
    assert fake.requests[0].full_url == ga.ANTHROPIC_URL, "base_url is ignored"
    assert fake.body(0)["max_tokens"] == 99
    assert fake.body(0)["output_config"] == {"effort": "low"}

    openai = ga.client_from_settings(_settings(base_url="https://llm.example/v1", model="m",
                                               api_key="k"))
    assert openai("s", "u") == "o"
    assert fake.requests[1].full_url == "https://llm.example/v1/chat/completions"


def test_client_from_settings_names_what_is_missing() -> None:
    with pytest.raises(ValueError, match="ALIAS_LLM_BASE_URL"):
        ga.client_from_settings(_settings(model="m", api_key="k"))
    with pytest.raises(ValueError, match="ALIAS_LLM_MODEL and ALIAS_LLM_API_KEY"):
        ga.client_from_settings(_settings(provider="anthropic", model="m"))
    with pytest.raises(ValueError, match="ALIAS_LLM_EFFORT"):
        ga.client_from_settings(_settings(provider="anthropic", model="m", api_key="k",
                                          effort="extreme"))
    with pytest.raises(ValueError, match="openai or anthropic"):
        ga.client_from_settings(_settings(provider="gemini", model="m", api_key="k"))
    # Anthropic needs no base URL.
    assert callable(ga.client_from_settings(
        _settings(provider="anthropic", model="m", api_key="k")))


def _claude_env(monkeypatch: pytest.MonkeyPatch, **extra: str) -> None:
    env = {"ALIAS_LLM_PROVIDER": "anthropic", "ALIAS_LLM_MODEL": "claude-opus-5-5",
           "ALIAS_LLM_API_KEY": "sk-test", "ALIAS_LLM_MAX_TOKENS": "4096"} | extra
    for key in ("ALIAS_LLM_BASE_URL", "ALIAS_LLM_EFFORT", "ALIAS_LLM_PRICE_IN",
                "ALIAS_LLM_PRICE_OUT", "ENRICH_BATCH_SIZE"):
        monkeypatch.delenv(key, raising=False)
    for key, value in env.items():
        monkeypatch.setenv(key, value)


def _hints(*ids: str) -> str:
    return json.dumps({i: ["موبایل"] for i in ids}, ensure_ascii=False)


def test_enrich_cli_runs_on_the_claude_api(
    http, monkeypatch: pytest.MonkeyPatch, tmp_path: Path, capsys: pytest.CaptureFixture[str]
) -> None:
    _claude_env(monkeypatch, ALIAS_LLM_PRICE_IN="4", ALIAS_LLM_PRICE_OUT="20")
    fake = http([_message({"type": "text", "text": _hints("2001", "2002")},
                          usage=(10_000, 1_000))])

    cache = tmp_path / "c.json"
    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(cache), "--limit", "2"],
                       sleep=lambda s: None) == 0
    assert fake.body()["model"] == "claude-opus-5-5"
    assert fake.body()["max_tokens"] == 4096
    assert fake.body()["output_config"] == {"effort": "low"}, "the default effort"
    assert len(enrich.read_cache(cache)) == 2
    out = capsys.readouterr().out
    # Opus 5.5: $4 / $20 per million: 10,000 * 4 + 1,000 * 20 = 60,000 / 1e6.
    assert "batch 1/1: 2 products, 2 with hints; tokens in 10,000 / out 1,000, est. $0.0600" in out
    assert "usage: tokens in 10,000 / out 1,000, est. $0.0600" in out


def test_enrich_prints_tokens_only_without_prices_and_honours_an_empty_effort(
    http, monkeypatch: pytest.MonkeyPatch, tmp_path: Path, capsys: pytest.CaptureFixture[str]
) -> None:
    _claude_env(monkeypatch, ALIAS_LLM_EFFORT="")
    fake = http([_message({"type": "text", "text": _hints("2001")}, usage=(500, 50))])
    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(tmp_path / "c.json"),
                        "--limit", "1"], sleep=lambda s: None) == 0
    assert "output_config" not in fake.body()
    out = capsys.readouterr().out
    assert "usage: tokens in 500 / out 50\n" in out
    assert "est." not in out


@pytest.mark.parametrize(("error", "words"), [
    (_api_error(401, "authentication_error", "invalid x-api-key"), "ALIAS_LLM_API_KEY"),
    (_api_error(400, "invalid_request_error",
                "Your credit balance is too low to access the Anthropic API."),
     "credit, billing or spend limit"),
])
def test_a_fatal_error_stops_the_whole_enrich_run_and_keeps_the_cache(
    http, monkeypatch: pytest.MonkeyPatch, tmp_path: Path,
    capsys: pytest.CaptureFixture[str], error: urllib.error.HTTPError, words: str,
) -> None:
    _claude_env(monkeypatch, ENRICH_BATCH_SIZE="2")
    fake = http([_message({"type": "text", "text": _hints("2001", "2002")}, usage=(100, 10)),
                 error,
                 _message({"type": "text", "text": "never asked"})])
    sleeps: list[float] = []
    cache = tmp_path / "c.json"

    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(cache)],
                       sleep=sleeps.append) == 1
    assert len(fake.requests) == 2, "no retry, no later batch"
    assert sleeps == []
    assert len(enrich.read_cache(cache)) == 2, "the first batch's answers are kept"
    captured = capsys.readouterr()
    assert "stopped: 2 products enriched" in captured.out
    assert "4 not asked" in captured.out
    assert "usage: tokens in 100 / out 10" in captured.out
    assert "error: run stopped" in captured.err and words in captured.err
    assert "sk-test" not in captured.out + captured.err

    # Fixed and rerun: only the products not in the cache are asked.
    fake = http([_message({"type": "text", "text": _hints("2003", "2004")}),
                 _message({"type": "text", "text": _hints("2005", "2006")})])
    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(cache)], sleep=sleeps.append) == 0
    assert len(enrich.read_cache(cache)) == 6


def test_429_and_network_errors_still_retry_within_enrich(
    http, monkeypatch: pytest.MonkeyPatch, tmp_path: Path
) -> None:
    _claude_env(monkeypatch)
    http([_http_error(429, "0"), urllib.error.URLError("reset"),
          _message({"type": "text", "text": _hints("2001")})])
    sleeps: list[float] = []
    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(tmp_path / "c.json"),
                        "--limit", "1"], sleep=sleeps.append) == 0
    assert sleeps == [2.0], "the URLError is retried by enrich's own backoff"


@pytest.mark.parametrize("module", ["gen_aliases", "gen_intents"])
def test_the_other_scripts_stop_on_a_fatal_error(
    http, monkeypatch: pytest.MonkeyPatch, tmp_path: Path,
    capsys: pytest.CaptureFixture[str], module: str,
) -> None:
    import gen_intents

    _claude_env(monkeypatch)
    http([_api_error(404, "not_found_error", "model: claude-nope")])
    out = tmp_path / "out.json"
    queries = tmp_path / "zero.csv"
    queries.write_text("normalized_q,searches,last_seen\nکامیونی,5,2026-12-01 10:00:00\n",
                       encoding="utf-8")
    if module == "gen_aliases":
        code = ga.main(["--queries-file", str(queries), "--out", str(out)])
    else:
        categories = tmp_path / "categories.json"
        categories.write_text('[{"id": 8, "name": "games", "products": 1}]', encoding="utf-8")
        tags = tmp_path / "tags.txt"
        tags.write_text("truck simulator\n", encoding="utf-8")
        code = gen_intents.main(["--queries-file", str(queries), "--categories",
                                 str(categories), "--tags", str(tags), "--out", str(out)])
    assert code == 1
    assert not out.exists()
    err = capsys.readouterr().err
    assert "run stopped" in err and "HTTP 404" in err and "claude-nope" in err


def test_cli_with_anthropic_and_no_key_exits(monkeypatch: pytest.MonkeyPatch,
                                              tmp_path: Path) -> None:
    monkeypatch.setenv("ALIAS_LLM_PROVIDER", "anthropic")
    monkeypatch.setenv("ALIAS_LLM_MODEL", "claude-sonnet-5-5")
    monkeypatch.delenv("ALIAS_LLM_API_KEY", raising=False)
    with pytest.raises(SystemExit):
        ga.main(["--csv", str(tmp_path / "x.csv")])


def test_prices_come_from_the_environment(monkeypatch: pytest.MonkeyPatch) -> None:
    import config

    monkeypatch.delenv("ALIAS_LLM_PRICE_IN", raising=False)
    monkeypatch.delenv("ALIAS_LLM_PRICE_OUT", raising=False)
    monkeypatch.delenv("ALIAS_LLM_EFFORT", raising=False)
    llm = config.load()["alias_llm"]
    assert (llm["price_in"], llm["price_out"], llm["effort"]) == (None, None, "low")

    monkeypatch.setenv("ALIAS_LLM_PRICE_IN", "0.10")
    monkeypatch.setenv("ALIAS_LLM_PRICE_OUT", "0.50")  # Haiku 5.5
    monkeypatch.setenv("ALIAS_LLM_EFFORT", "")
    llm = config.load()["alias_llm"]
    assert (llm["price_in"], llm["price_out"], llm["effort"]) == (0.10, 0.50, "")

    monkeypatch.setenv("ALIAS_LLM_PRICE_IN", "two dollars")
    with pytest.raises(ValueError, match="ALIAS_LLM_PRICE_IN"):
        config.load()
