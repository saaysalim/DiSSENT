"""Help assistant search (plan phase 2, 10/12/2026).

A SEPARATE Chroma collection ("help"), kept in memory, built only from the answers on the
website's Help page. The website writes them to help_answers.json (docs/backend/help/, mounted
read-only at /app/help). This collection never contains reports, messages or user data, and
the legal knowledge base (dissent_law) is not touched.

The question text is never logged or stored. Only the ids and scores of the best answers are
returned; the website shows the text (so it can show it in the visitor's language).
"""
import hashlib
import json
import os
import threading

HELP_FILE = os.environ.get('AI_HELP_FILE', '/app/help/help_answers.json')
COLLECTION = 'help'


class HelpUnavailable(Exception):
    pass


class HelpIndex:
    def __init__(self):
        self._lock = threading.Lock()
        self._collection = None
        self.content_hash = ''
        self.size = 0

    def load(self):
        """(Re)builds the collection when help_answers.json changed. Cheap when it did not."""
        try:
            with open(HELP_FILE, 'rb') as f:
                raw = f.read()
        except OSError as error:
            raise HelpUnavailable('help answers file missing') from error
        new_hash = hashlib.sha256(raw).hexdigest()
        if new_hash == self.content_hash and self._collection is not None:
            return
        with self._lock:
            if new_hash == self.content_hash and self._collection is not None:
                return
            items = json.loads(raw.decode('utf-8'))['items']
            import chromadb
            from chromadb.config import Settings
            from chromadb.utils.embedding_functions import ONNXMiniLM_L6_V2

            client = chromadb.EphemeralClient(settings=Settings(anonymized_telemetry=False, allow_reset=True))
            try:
                client.delete_collection(COLLECTION)
            except Exception:
                pass
            collection = client.create_collection(COLLECTION, embedding_function=ONNXMiniLM_L6_V2(),
                                                  metadata={'hnsw:space': 'cosine'})
            collection.add(ids=[i['id'] for i in items], documents=[i['text'] for i in items],
                           metadatas=[{'section': i.get('section', '')} for i in items])
            self._collection = collection
            self.content_hash = new_hash
            self.size = len(items)

    def search(self, question, n=3):
        """The n closest answers: [{'id', 'score'}], score = cosine similarity (higher is closer)."""
        if self._collection is None or self.size == 0:
            raise HelpUnavailable('help collection not loaded')
        res = self._collection.query(query_texts=[question], n_results=min(n, self.size), include=['distances'])
        return [{'id': i, 'score': round(1.0 - float(d), 4)} for i, d in zip(res['ids'][0], res['distances'][0])]
