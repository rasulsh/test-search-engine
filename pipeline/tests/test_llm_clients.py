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


def _http_error(code: int, retry_after: str | None = None) -> urllib.error.HTTPError:
    headers = email.message.Message()
    if retry_after is not None:
        headers["retry-after"] = retry_after
    return urllib.error.HTTPError(ga.ANTHROPIC_URL, code, "error", headers, io.BytesIO(b"{}"))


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


def _message(*blocks: dict[str, Any], stop: str = "end_turn") -> dict[str, Any]:
    return {"type": "message", "role": "assistant", "content": list(blocks), "stop_reason": stop}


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
    }  # no temperature, top_p or thinking
    assert fake.timeouts == [30]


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


@pytest.mark.parametrize("code", [400, 401, 500])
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
            "max_tokens": 2048} | overrides


def test_client_from_settings_picks_the_provider(http) -> None:
    fake = http([_message({"type": "text", "text": "a"}),
                 {"choices": [{"message": {"content": "o"}}]}])
    anthropic = ga.client_from_settings(_settings(
        provider=" Anthropic ", base_url="https://ignored.example/v1", model="claude-sonnet-5-5",
        api_key="k", max_tokens=99))
    assert anthropic("s", "u") == "a"
    assert fake.requests[0].full_url == ga.ANTHROPIC_URL, "base_url is ignored"
    assert fake.body(0)["max_tokens"] == 99

    openai = ga.client_from_settings(_settings(base_url="https://llm.example/v1", model="m",
                                               api_key="k"))
    assert openai("s", "u") == "o"
    assert fake.requests[1].full_url == "https://llm.example/v1/chat/completions"


def test_client_from_settings_names_what_is_missing() -> None:
    with pytest.raises(ValueError, match="ALIAS_LLM_BASE_URL"):
        ga.client_from_settings(_settings(model="m", api_key="k"))
    with pytest.raises(ValueError, match="ALIAS_LLM_MODEL and ALIAS_LLM_API_KEY"):
        ga.client_from_settings(_settings(provider="anthropic", model="m"))
    with pytest.raises(ValueError, match="openai or anthropic"):
        ga.client_from_settings(_settings(provider="gemini", model="m", api_key="k"))
    # Anthropic needs no base URL.
    assert callable(ga.client_from_settings(
        _settings(provider="anthropic", model="m", api_key="k")))


def test_enrich_cli_runs_on_the_claude_api(
    http, monkeypatch: pytest.MonkeyPatch, tmp_path: Path
) -> None:
    for key, value in {"ALIAS_LLM_PROVIDER": "anthropic", "ALIAS_LLM_MODEL": "claude-opus-5-5",
                       "ALIAS_LLM_API_KEY": "sk-test", "ALIAS_LLM_MAX_TOKENS": "4096"}.items():
        monkeypatch.setenv(key, value)
    monkeypatch.delenv("ALIAS_LLM_BASE_URL", raising=False)
    reply = json.dumps({"2001": ["موبایل"], "2002": ["هدست"]}, ensure_ascii=False)
    fake = http([_message({"type": "text", "text": reply})])

    cache = tmp_path / "c.json"
    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(cache), "--limit", "2"],
                       sleep=lambda s: None) == 0
    assert fake.body()["model"] == "claude-opus-5-5"
    assert fake.body()["max_tokens"] == 4096
    assert len(enrich.read_cache(cache)) == 2


def test_cli_with_anthropic_and_no_key_exits(monkeypatch: pytest.MonkeyPatch,
                                              tmp_path: Path) -> None:
    monkeypatch.setenv("ALIAS_LLM_PROVIDER", "anthropic")
    monkeypatch.setenv("ALIAS_LLM_MODEL", "claude-sonnet-5-5")
    monkeypatch.delenv("ALIAS_LLM_API_KEY", raising=False)
    with pytest.raises(SystemExit):
        ga.main(["--csv", str(tmp_path / "x.csv")])
