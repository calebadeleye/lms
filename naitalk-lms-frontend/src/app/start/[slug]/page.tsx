import { redirect } from 'next/navigation';
import { getOptionalUser } from '@/lib/auth-server';

/**
 * Target of the "Start your course" button in the purchase email. The email
 * can be opened anywhere — often on a device that isn't signed in — so this
 * sends a signed-in learner straight to the course page and anyone else
 * through login first, which then brings them back to it.
 */
export default async function StartCoursePage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  const coursePath = `/courses/${encodeURIComponent(slug)}`;

  const user = await getOptionalUser();

  redirect(user ? coursePath : `/login?redirect=${encodeURIComponent(coursePath)}`);
}
