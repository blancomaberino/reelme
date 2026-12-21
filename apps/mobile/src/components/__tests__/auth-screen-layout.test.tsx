import { fireEvent, render, screen } from '@testing-library/react-native';
import { Text } from 'react-native';

import { AuthScreenLayout } from '@/components/auth-screen-layout';

import { mockRouter } from '../../../jest.setup';

afterEach(() => mockRouter.canGoBack.mockReturnValue(true));

const screenWith = (canGoBack: boolean) => {
  mockRouter.canGoBack.mockReturnValue(canGoBack);
  render(
    <AuthScreenLayout title="Welcome back">
      <Text>form</Text>
    </AuthScreenLayout>,
  );
};

it('takes a guest back to the screen they opened it over', () => {
  screenWith(true);

  fireEvent.press(screen.getByTestId('auth-back'));

  expect(mockRouter.back).toHaveBeenCalled();
});

it('offers the map when there is nothing behind it', () => {
  screenWith(false);

  expect(screen.queryByTestId('auth-back')).toBeNull();
  fireEvent.press(screen.getByText('Explore without an account'));
  expect(mockRouter.replace).toHaveBeenCalledWith('/(main)/map');
});
