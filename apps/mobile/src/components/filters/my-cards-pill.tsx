import { router } from 'expo-router';

import { OptionPill } from '@/components/filters/option-pill';
import { useT } from '@/i18n';
import { useSettingsStore } from '@/stores/settings';

/** "With my cards", or the way to choose them while there are none. */
export function MyCardsPill({
  selected,
  onChange,
  onLeave,
}: {
  selected: boolean;
  onChange: (on: boolean) => void;
  /** Before leaving for "Mis tarjetas": a sheet closes itself here. */
  onLeave?: () => void;
}) {
  const t = useT();
  const hasCards = useSettingsStore((s) => s.myCards.length > 0);

  return hasCards ? (
    <OptionPill icon="card-outline" label={t('filters.myCards')} selected={selected} onPress={() => onChange(!selected)} />
  ) : (
    <OptionPill
      icon="card-outline"
      label={t('filters.chooseMyCards')}
      selected={false}
      onPress={() => {
        onLeave?.();
        router.push('/cards');
      }}
    />
  );
}
