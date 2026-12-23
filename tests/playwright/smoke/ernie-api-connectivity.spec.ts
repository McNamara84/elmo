import { test, expect, type APIRequestContext } from '@playwright/test';

/** Call the same authenticated ERNIE source as the ELMO instance under test. */
function requestErnie(request: APIRequestContext, path: string) {
  const { ERNIE_URL, ERNIE_API_KEY } = process.env;
  if (!ERNIE_URL || !ERNIE_API_KEY) {
    throw new Error('Both ERNIE_URL and ERNIE_API_KEY are required for ERNIE connectivity tests.');
  }
  return request.get(`${ERNIE_URL.replace(/\/$/, '')}/api/v1/${path}`, {
    headers: { 'X-API-Key': ERNIE_API_KEY },
  });
}

test.describe('ERNIE API Connectivity', () => {
  test('ERNIE API is alive (direct connectivity test)', async ({ request }) => {
    const response = await requestErnie(request, 'doc');
    // The documentation may be absent or redirected. Access denials must be visible.
    expect([200, 301, 404]).toContain(response.status());
  });

  test('ELMO serves the description types returned by ERNIE', async ({ request }) => {
    // ELMO can also return HTTP 200 with a shorter fallback list during an outage.
    const source = await requestErnie(request, 'description-types/elmo');
    expect(source.status()).toBe(200);
    const response = await request.get('/api/v2/vocabs/descriptiontypes');
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(await source.json());
  });

  test('ERNIE API returns expected description types structure', async ({ request }) => {
    const response = await requestErnie(request, 'description-types/elmo');
    expect(response.status()).toBe(200);

    const data = await response.json();
    expect(Array.isArray(data)).toBe(true);
    expect(data.length).toBeGreaterThan(0);
    for (const type of data) {
      expect(type).toHaveProperty('id');
      expect(type).toHaveProperty('name');
    }
  });
});
